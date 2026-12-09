# phpize's own rule regenerates a stale *_arginfo.h with the installed PHP's build/gen_stub.php,
# whose output differs from the vendored gen/gen_stub.php that wrote the committed files; the
# stubs gate keys on the stub hash and cannot tell. Same target and prerequisite: this replaces it.
%_arginfo.h: %.stub.php
	@php="$(PHP)"; test -n "$$php" || php="$(PHP_EXECUTABLE)"; \
	if test -e "$(top_srcdir)/gen/gen_stub.php" && test -n "$$php"; then \
		echo Parse $< to generate $@; \
		$$php $(top_srcdir)/gen/gen_stub.php $< && touch $@; \
	fi
