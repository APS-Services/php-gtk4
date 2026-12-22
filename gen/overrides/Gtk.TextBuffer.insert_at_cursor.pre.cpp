/**
 * Inserts $len bytes of $text at the cursor (-1, the default, inserts all of it; a given
 * count must end on a UTF-8 character boundary). Calls `insert`, using the current cursor
 * position as the insertion point.
 */
if (!check_text_len(text, len, 2)) RETURN_THROWS();
