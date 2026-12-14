**A message with a part slightly wider than the reading pane no longer flickers.** A table a few
pixels too wide gave the message a scrollbar of its own, which made the text wrap differently, which
changed the height the message was given, sixty times a second, so nothing could be read. The
message itself no longer has scrollbars: the pane scrolls it, and a wide table still scrolls
sideways. Messages are also measured at their real width now, so a long one no longer ends in a few
lines of empty sheet. No schema change.
