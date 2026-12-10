import { test } from 'node:test'
import assert from 'node:assert/strict'
import { shuffled } from '../../resources/js/shuffled.js'

test('returns the same items as a new array, leaving the input alone', () => {
    const items = ['a', 'b', 'c', 'd']
    const result = shuffled(items)

    assert.notEqual(result, items)
    assert.deepEqual(items, ['a', 'b', 'c', 'd'])
    assert.deepEqual([...result].sort(), ['a', 'b', 'c', 'd'])
})

// The players store the correct answer first in most exercises, so the first
// item must not keep its place more often than chance. Over 40,000 shuffles of
// 4 items each item lands first 25% of the time give or take about 0.2%; the
// biased random-comparator sort this replaced kept it there about 36%.
test('puts every item first equally often', () => {
    const runs = 40_000
    const firsts = { a: 0, b: 0, c: 0, d: 0 }

    for (let i = 0; i < runs; i++) {
        firsts[shuffled(['a', 'b', 'c', 'd'])[0]]++
    }

    for (const [item, count] of Object.entries(firsts)) {
        assert.ok(Math.abs(count / runs - 0.25) < 0.015, `${item} came first ${(count / runs * 100).toFixed(1)}% of the time`)
    }
})

test('handles empty and single-item lists', () => {
    assert.deepEqual(shuffled([]), [])
    assert.deepEqual(shuffled(['only']), ['only'])
})
