Added: Jobs::recoverStale(seconds) puts a dead worker's running rows back to pending when they have attempts left and marks the rest failed, so a one-shot job never runs twice
Fixed: Jobs::markDone() and markFailed() write only a row that is still running, and runNext() fences its outcome on the attempt it claimed, so a late worker cannot overwrite a recovered or finished row
