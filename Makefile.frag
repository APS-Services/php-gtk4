# phpize's own rule regenerates a stale *_arginfo.h with the installed PHP's build/gen_stub.php,
# whose output differs from the vendored gen/gen_stub.php that wrote the committed files; the
# stubs gate keys on the stub hash and cannot tell. Same target and prerequisite: this replaces it.
%_arginfo.h: %.stub.php
	@php="$(PHP)"; test -n "$$php" || php="$(PHP_EXECUTABLE)"; \
	if test -e "$(top_srcdir)/gen/gen_stub.php" && test -n "$$php"; then \
		echo Parse $< to generate $@; \
		$$php $(top_srcdir)/gen/gen_stub.php $< && touch $@; \
	fi

# The commit in Gtk4\BUILD_INFO (src/build_info.cpp), looked up on every make: one recorded by configure
# went stale with the next commit, since a plain make never reconfigures (nor does ci.sh but for a new
# VERSION, configure arguments, .cpp list or config.m4). From ./.git-commit in a source archive (git
# archive's export-subst replaces its placeholder: the release tarball, the GitHub zipball PIE builds
# from), else from the checkout's own git - "own", because a tree extracted under some unrelated
# repository must not report that one's HEAD. Written only when it changed, so a new commit recompiles
# src/build_info.cpp alone and an unchanged tree nothing. A checkout git cannot read (no git, or another
# user's: `su -c 'make install'`) keeps the header it has, with a warning, rather than "unknown".
build_revision.h: gtk4-revision-check
	@rev=`head -n1 "$(top_srcdir)/.git-commit" 2>/dev/null`; \
	case "$$rev" in *[!0-9a-f]*|'') rev=;; esac; \
	if test -z "$$rev"; then \
		top=`git -C "$(top_srcdir)" rev-parse --show-toplevel 2>/dev/null`; \
		if test -n "$$top" && test "$$top" = "`cd "$(top_srcdir)" && pwd -P`"; then \
			rev=`git -C "$(top_srcdir)" rev-parse --short HEAD 2>/dev/null`; \
		fi; \
		if test -z "$$rev" && test -e "$(top_srcdir)/.git"; then \
			echo "warning: git cannot read $(top_srcdir), $@ keeps the commit it has" >&2; \
			test -f $@ && exit 0; \
		fi; \
	fi; \
	line="#define PHPGTK_GIT_REVISION \"$${rev:-unknown}\""; \
	test "`cat $@ 2>/dev/null`" = "$$line" || echo "$$line" > $@
gtk4-revision-check:
.PHONY: gtk4-revision-check
src/build_info.lo: build_revision.h
