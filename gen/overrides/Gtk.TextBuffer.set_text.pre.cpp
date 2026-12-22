/**
 * Deletes the current contents of the buffer and inserts $text instead. $len is a byte
 * count into $text (-1, the default, inserts all of it) and must end on a UTF-8 character
 * boundary. This is automatically marked as an irreversible action in the undo stack.
 */
if (!check_text_len(text, len, 2)) RETURN_THROWS();
