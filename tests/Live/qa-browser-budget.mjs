// Large live fixtures can drive four operations, each with three
// bounded 180-second attempts and backoff. Preserve cleanup headroom.
export function qaBrowserBudget(live, plaintextSize = 0) {
    if (live && plaintextSize > 2 * 1024 * 1024) {
        return { clientMs: 2_500_000, browserMs: 2_530_000 };
    }
    return live
        ? { clientMs: 900_000, browserMs: 930_000 }
        : { clientMs: 90_000, browserMs: 100_000 };
}
