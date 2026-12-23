/**
 * Inserts $len bytes of Pango markup at position $iter (-1, the default, inserts all of
 * it; a given count must end on a UTF-8 character boundary). $iter is revalidated to
 * point to the end of the inserted text.
 */
if (!check_text_len(markup, len, 3)) RETURN_THROWS();
