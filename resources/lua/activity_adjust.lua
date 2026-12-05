-- Adds a signed amount to one cell of a user's cached activity window.
--
-- KEYS: the user's activity hash.
-- ARGV: the cell's field (`{day}:{type}`), then the amount to add.
--
-- A user with no cached window is left alone: creating the hash from one cell
-- would publish what reads as a full, mostly-zero window. A count never goes
-- below zero, so removing a completion the window never counted cannot turn it
-- negative.
--
-- Returns the cell's new count, or nil when the user has no cached window.

if redis.call('exists', KEYS[1]) == 0 then
    return nil
end

local n = redis.call('hincrby', KEYS[1], ARGV[1], ARGV[2])
if n < 0 then
    redis.call('hset', KEYS[1], ARGV[1], 0)
    return 0
end

return n
