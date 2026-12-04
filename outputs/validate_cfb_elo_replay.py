#!/usr/bin/env python3
"""Read-only independent CFB Elo candidate validator (stdlib only).
Usage: python3 outputs/validate_cfb_elo_replay.py candidate.json [--games source.json]
Source may be an array or {'games': [...]}; no DB/network writes.
"""
import argparse
import collections
import json
import math
from pathlib import Path


def unpack(path):
    value = json.loads(Path(path).read_text())
    if isinstance(value, dict) and isinstance(value.get('output'), str):
        value = json.loads(value['output'])
    if isinstance(value, dict) and 'payload' in value:
        value = json.loads(value['payload']) if isinstance(value['payload'], str) else value['payload']
    return value


def php_round(value, digits=0):
    scale = 10 ** digits
    return math.copysign(math.floor(abs(value) * scale + 0.5), value) / scale


def validate(payload, games=None):
    config = payload['elo_config']
    default = float(config.get('default_rating', 1500))
    factor = float(config.get('offseason_regression_factor', .3))
    initial = {(int(r['season']), int(r['team_id'])): r for r in payload['initializations']}
    state, endpoints, latest_season, pairs = {}, {}, {}, collections.defaultdict(list)
    errors, gaps = [], []
    game_map = {int(g['id']): g for g in (games or [])}
    last_order = None
    formula_checks = 0
    rounding_net_changes = []
    for row in payload['rows']:
        season, team, game = int(row['season']), int(row['team_id']), int(row['game_id'])
        key = (season, team)
        before, after, delta = map(float, (row['elo_before'], row['elo_rating'], row['elo_change']))
        if key not in state:
            init = initial.get(key)
            if not init:
                errors.append(f'missing initialization {key}')
                continue
            expected_prior = endpoints[team] if latest_season.get(team) == season - 1 else default
            expected_initial = php_round(expected_prior * (1 - factor) + default * factor)
            if float(init['prior_rating']) != expected_prior or float(init['initial_rating']) != expected_initial:
                errors.append(f'bad offseason initialization {key}')
            if team in latest_season and latest_season[team] < season - 1:
                gaps.append({'team_id': team, 'from_season': latest_season[team], 'to_season': season,
                             'initial_rating': init['initial_rating'], 'policy': 'cold start at configured default'})
            state[key] = float(init['initial_rating'])
        if before != state[key] or after - before != delta or not math.isfinite(after):
            errors.append(f'broken transition game={game} team={team}')
        state[key], endpoints[team], latest_season[team] = after, after, season
        pairs[game].append(row)
    for game_id, rows in pairs.items():
        if len(rows) != 2 or len({r['team_id'] for r in rows}) != 2:
            errors.append(f'incomplete pair game={game_id}')
            continue
        net_change = sum(float(r['elo_change']) for r in rows)
        if net_change != 0:
            rounding_net_changes.append({'game_id': game_id, 'net_change': net_change})
        if net_change != 0:
            errors.append(f'net game transfer is not zero-sum game={game_id}')
        if game_map:
            game = game_map.get(game_id)
            if not game:
                errors.append(f'missing source game={game_id}')
                continue
            order = (int(game['season']), str(game['game_date'])[:10], str(game.get('game_time') or '00:00:00'), game_id)
            if last_order and order < last_order:
                errors.append(f'out of chronological order game={game_id}')
            last_order = order
            home = next((r for r in rows if int(r['team_id']) == int(game['home_team_id'])), None)
            away = next((r for r in rows if int(r['team_id']) == int(game['away_team_id'])), None)
            if not home or not away:
                errors.append(f'wrong participants game={game_id}')
                continue
            h, a = game.get('home_score'), game.get('away_score')
            if game['status'] != 'STATUS_FINAL' or h is None or a is None or h == a or min(h, a) < 0:
                errors.append(f'invalid source result game={game_id}')
                continue
            home_before, away_before = float(home['elo_before']), float(away['elo_before'])
            neutral = game.get('neutral_site') in (True, 1, '1')
            advantage = 0 if neutral else float(config['home_field_advantage'])
            expected = 1 / (1 + 10 ** ((away_before - home_before - advantage) / 400))
            k = float(config['base_k_factor'])
            season_type = str(game.get('season_type'))
            if season_type in ('2', 'regular') and 1 <= int(game.get('week') or 0) <= int(config['recency_weeks']):
                k *= float(config['recency_multiplier'])
            if season_type in ('3', 'postseason'):
                k *= float(config['playoff_multiplier'])
            k *= min(float(config['max_mov_multiplier']), 1 + math.log(abs(h - a) + 1) * float(config['mov_coefficient']))
            delta = php_round(k * ((1 if h > a else 0) - expected))
            if float(home['elo_rating']) != home_before + delta or float(away['elo_rating']) != away_before - delta:
                errors.append(f'formula mismatch game={game_id}')
            formula_checks += 1
    if {int(k): float(v) for k, v in payload['ratings'].items()} != endpoints:
        errors.append('final endpoints do not match history')
    return {'valid': not errors, 'games': len(pairs), 'rows': len(payload['rows']),
            'teams': len(endpoints), 'initializations': len(initial), 'source_formula_checks': formula_checks,
            'integer_rounding_drift_games': len(rounding_net_changes),
            'integer_rounding_drift_total': sum(r['net_change'] for r in rounding_net_changes),
            'seasons': sorted({int(r['season']) for r in payload['rows']}), 'season_gaps': gaps,
            'errors': errors, 'retrospective': True, 'accuracy_validated': False}


if __name__ == '__main__':
    parser = argparse.ArgumentParser()
    parser.add_argument('candidate')
    parser.add_argument('--games')
    args = parser.parse_args()
    payload = unpack(args.candidate)
    source = json.loads(Path(args.games or args.candidate).read_text())
    if isinstance(source, dict) and isinstance(source.get('output'), str):
        source = json.loads(source['output'])
    if isinstance(source, dict):
        games = source.get('source_games', source.get('games'))
    else:
        games = source if args.games else None
    result = validate(payload, games)
    print(json.dumps(result, indent=2))
    raise SystemExit(0 if result['valid'] else 1)
