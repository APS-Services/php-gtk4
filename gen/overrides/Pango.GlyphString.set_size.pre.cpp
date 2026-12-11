/**
 * Resize the glyph string to $new_len glyphs.
 *
 * Pango reallocates and leaves the new entries as the allocator left them, so a string that
 * grew would answer extents() and get_width() from uninitialised memory; here every grown entry
 * is PANGO_GLYPH_EMPTY with no geometry and cluster 0 - the glyph Pango draws and measures as
 * nothing - so a fresh string measures as empty until something shapes into it. A negative
 * length is refused before Pango's own assertion sees it.
 */
if (new_len < 0) {
  zend_argument_value_error(1, "must be greater than or equal to 0");
  RETURN_THROWS();
}
const int old_len = self->num_glyphs;
