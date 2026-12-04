/** API canonical markets use home handicaps; dashboard and legacy values use home margins. */
export function predictionHomeMargin(
    prediction: unknown,
    usesHomeMargin = false,
): number | null {
    if (!prediction || typeof prediction !== 'object') return null;
    const value = prediction as Record<string, unknown>;
    const spread = value.predicted_spread;
    if (typeof spread !== 'number' && typeof spread !== 'string') return null;
    if (typeof spread === 'string' && spread.trim() === '') return null;
    const parsed = Number(spread);
    if (!Number.isFinite(parsed)) return null;
    if ('spread_convention' in value) {
        if (value.spread_convention === 'home_margin') return parsed;
        if (value.spread_convention === 'home_handicap')
            return parsed === 0 ? 0 : -parsed;
        return null; // Unknown explicit conventions must not be guessed.
    }
    const canonicalMarket =
        !usesHomeMargin &&
        value.phase === 'pregame' &&
        typeof value.revision === 'number' &&
        typeof value.game !== 'string';
    return canonicalMarket && parsed !== 0 ? -parsed : parsed;
}
