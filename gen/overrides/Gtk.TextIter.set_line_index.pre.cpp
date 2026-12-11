/**
 * Moves $iter within its line, to the given byte index. The index counts from the start of
 * the line and must land on a UTF-8 character boundary; one past the end of the line is
 * clamped by GTK, a negative one is a `g_error()` that would end the process.
 */
if (byte_on_line < 0) {
  zend_argument_value_error(1, "must be greater than or equal to 0");
  RETURN_THROWS();
}
if (byte_on_line > gtk_text_iter_get_bytes_in_line(self)) {  // GTK asserts this one
  zend_argument_value_error(1, "must not be past the end of the line");
  RETURN_THROWS();
}
