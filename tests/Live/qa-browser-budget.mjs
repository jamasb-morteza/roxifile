// The live fixture may drive three 75-second attempts plus backoff for
// multiple operations before PHP responds. Keep the browser alive through
// those bounded retries, and leave the parent time to clean remote fixtures.
export function qaBrowserBudget(live) {
    return live
        ? { clientMs: 900_000, browserMs: 930_000 }
        : { clientMs: 90_000, browserMs: 100_000 };
}
