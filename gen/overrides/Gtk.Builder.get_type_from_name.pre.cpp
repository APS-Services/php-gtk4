/**
 * Looks up a type by name, as a document's `class="..."` is resolved.
 *
 * Through php-gtk4's scope, which a builder gets first if it has GTK's own (`$builder->scope =
 * null`, a builder a document built): GTK's would call whatever symbol the name spells, without
 * its argument (`cairo_pattern_get_type()` for `CairoPattern`). Null for a name no type answers to.
 */
ensure_php_scope(self);
