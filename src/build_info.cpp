// Gtk4\BUILD_INFO and gtk4.build_info: "built <date>, git <commit>". In a file of its own because
// the commit changes with every commit: make rewrites build_revision.h when it does (Makefile.frag)
// and then compiles only this file again, not the registration in gtk4.cpp.
#include "php_gtk4.h"
// config.w32 defines PHPGTK_GIT_REVISION at configure time: a Linux build's header in a shared tree
// must not override it
#if !defined(PHPGTK_GIT_REVISION) && __has_include("build_revision.h")
#include "build_revision.h"  // PHPGTK_GIT_REVISION
#endif

#ifndef PHPGTK_GIT_REVISION
#define PHPGTK_GIT_REVISION "unknown"
#endif
#ifndef PHPGTK_BUILD_DATE
#define PHPGTK_BUILD_DATE "unknown"
#endif
#define PHPGTK_BUILD_INFO_TEXT "built " PHPGTK_BUILD_DATE ", git " PHPGTK_GIT_REVISION

namespace {
PHP_INI_BEGIN()
PHP_INI_ENTRY("gtk4.build_info", PHPGTK_BUILD_INFO_TEXT, PHP_INI_SYSTEM, nullptr)
PHP_INI_END()
}  // namespace

namespace phpgtk {

const char build_info[] = PHPGTK_BUILD_INFO_TEXT;

// Registers gtk4.build_info next to the module's other ini entries (UNREGISTER_INI_ENTRIES() in
// MSHUTDOWN removes every entry of the module).
void build_info_minit(int type, int module_number) {
  REGISTER_INI_ENTRIES();
}

}  // namespace phpgtk
