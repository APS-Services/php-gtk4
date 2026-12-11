/**
 * Inserts $len bytes of $text at $iter like `insert`, but only if the location is
 * editable ($default_editable decides where no tag says). Pass -1 for all of $text; a
 * given count must end on a UTF-8 character boundary.
 */
if (!check_text_len(text, len, 3)) RETURN_THROWS();
