/**
 * Inserts $len bytes of $text at the cursor like `insert_interactive`, but only if the
 * cursor position is editable. Pass -1 for all of $text; a given count must end on a
 * UTF-8 character boundary.
 */
if (!check_text_len(text, len, 2)) RETURN_THROWS();
