if (new_len > old_len) {
  const auto grown = static_cast<size_t>(new_len - old_len);
  memset(self->glyphs + old_len, 0, grown * sizeof(PangoGlyphInfo));
  memset(self->log_clusters + old_len, 0, grown * sizeof(int));
  for (int i = old_len; i < new_len; i++) self->glyphs[i].glyph = PANGO_GLYPH_EMPTY;
}
