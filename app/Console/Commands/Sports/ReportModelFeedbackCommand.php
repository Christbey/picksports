<?php

namespace App\Console\Commands\Sports;

use App\Models\BetDecision;
use App\Models\ModelArtifact;
use Illuminate\Console\Command;

class ReportModelFeedbackCommand extends Command
{
    protected $signature = 'sports:report-model-feedback {artifact : Model artifact UUID}';

    protected $description = 'Report settled ROI, counterfactual ROI, CLV, calibration, and no-bet reasons';

    public function handle(): int
    {
        $artifact = ModelArtifact::query()->findOrFail((string) $this->argument('artifact'));
        $decisions = BetDecision::query()
            ->with(['settlement', 'shadowOutput'])
            ->where('model_artifact_id', $artifact->id)
            ->get();
        $settled = $decisions->filter(fn (BetDecision $decision): bool => $decision->settlement !== null);
        $bets = $settled->filter(fn (BetDecision $decision): bool => $decision->is_bet);
        $pricedBets = $bets->filter(fn (BetDecision $decision): bool => is_numeric($decision->settlement?->profit_units));
        $pricedShadow = $settled->filter(fn (BetDecision $decision): bool => is_numeric(data_get($decision->settlement?->metadata, 'shadow_profit_units')));
        $actualProfit = (float) $pricedBets->sum(fn (BetDecision $decision): float => (float) $decision->settlement?->profit_units);
        $shadowProfit = (float) $pricedShadow->sum(
            fn (BetDecision $decision): float => (float) data_get($decision->settlement?->metadata, 'shadow_profit_units', 0.0)
        );
        $brierRows = $settled->filter(function (BetDecision $decision): bool {
            $output = $decision->shadowOutput;
            $market = strtolower(trim((string) $decision->market_type));
            $key = strtolower(trim((string) $decision->market_key));
            if ($output === null || ModelArtifact::normalizeMarketType((string) $output->market_type) !== 'win_probability'
                || in_array($market, ['first_3_moneyline', 'first_5_moneyline'], true)
                || in_array($key, ['h2h_1st_3_innings', 'h2h_1st_5_innings'], true)
                || (! in_array($market, ['moneyline', 'winner', 'win_probability'], true) && $key !== 'h2h')
                || ! in_array($decision->settlement->result_status, ['win', 'loss'], true)) {
                return false;
            }
            foreach (['baseline_output', 'challenger_output'] as $attribute) {
                // Inspect stored scalars before model float casts can turn malformed text into zero.
                $value = $output->getAttributes()[$attribute] ?? null;
                if (! is_numeric($value) || ! is_finite((float) $value) || (float) $value < 0.0 || (float) $value > 1.0) {
                    return false;
                }
            }
            $result = $decision->settlement->result_value;

            return is_numeric($result) && is_finite((float) $result) && (float) $result !== 0.0;
        });
        $clvRows = $settled->filter(
            fn (BetDecision $decision): bool => $decision->settlement?->clv !== null
        );
        $score = fn (string $attribute): ?float => $brierRows->isEmpty() ? null : (float) $brierRows->avg(function (BetDecision $decision) use ($attribute): float {
            $homeProbability = (float) $decision->shadowOutput->{$attribute};
            $homeWon = (float) $decision->settlement->result_value > 0 ? 1.0 : 0.0;

            return ($homeProbability - $homeWon) ** 2;
        });
        $baselineBrier = $score('baseline_output');
        $brier = $score('challenger_output');
        $noBetReasons = $decisions
            ->where('is_bet', false)
            ->flatMap(fn (BetDecision $decision): array => (array) $decision->eligibility_reasons)
            ->countBy()
            ->sortDesc();

        $this->info('Model Settlement Feedback');
        $this->line('Artifact: '.$artifact->id);
        $this->table(
            ['Metric', 'Value'],
            [
                ['Decisions', (string) $decisions->count()],
                ['Settled decisions', (string) $settled->count()],
                ['Tracked bets', (string) $bets->count()],
                ['Priced tracked bets', (string) $pricedBets->count()],
                ['Unpriced settled bets', (string) ($bets->count() - $pricedBets->count())],
                ['Actual ROI', $pricedBets->isEmpty() ? 'N/A' : number_format($actualProfit / $pricedBets->count() * 100, 2).'%'],
                ['Counterfactual ROI', $pricedShadow->isEmpty() ? 'N/A' : number_format($shadowProfit / $pricedShadow->count() * 100, 2).'%'],
                ['Average CLV probability', $clvRows->isEmpty()
                    ? 'N/A'
                    : number_format((float) $clvRows->avg(fn (BetDecision $decision): ?float => $decision->settlement?->clv), 4)],
                ['Calibration observations', (string) $brierRows->count()],
                ['Baseline Brier', $baselineBrier === null ? 'N/A' : number_format($baselineBrier, 4)],
                ['Challenger Brier', $brier === null ? 'N/A' : number_format((float) $brier, 4)],
            ],
        );

        if ($noBetReasons->isNotEmpty()) {
            $this->newLine();
            $this->info('Why The Model Did Not Bet');
            $this->table(
                ['Reason', 'Count'],
                $noBetReasons->map(fn (int $count, string $reason): array => [$reason, (string) $count])->values()->all(),
            );
        }

        return self::SUCCESS;
    }
}
