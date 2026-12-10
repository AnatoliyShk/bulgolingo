// A shuffled copy of items, every order equally likely (Fisher–Yates). Sorting
// with a random comparator is not: it keeps items near where they started, so
// an answer stored first would show first far more often than its share.
export function shuffled(items) {
    const copy = [...items]

    for (let i = copy.length - 1; i > 0; i--) {
        const j = Math.floor(Math.random() * (i + 1))
        ;[copy[i], copy[j]] = [copy[j], copy[i]]
    }

    return copy
}
