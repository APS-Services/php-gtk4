/**
 * Moves $iter within its line, to the given character offset. One past the end of the line
 * is clamped by GTK, a negative offset is a `g_error()` that would end the process.
 */
if (char_on_line < 0) {
  zend_argument_value_error(1, "must be greater than or equal to 0");
  RETURN_THROWS();
}
if (char_on_line > gtk_text_iter_get_chars_in_line(self)) {  // GTK asserts this one
  zend_argument_value_error(1, "must not be past the end of the line");
  RETURN_THROWS();
}
