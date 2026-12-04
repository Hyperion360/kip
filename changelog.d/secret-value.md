Added: `Kip\Secret` wraps a sensitive string so dumps, traces, string interpolation, JSON encoding and serialization cannot leak it; the plaintext leaves only through `reveal()`.
