# Patches to GTK (Windows)

`bin/build-gtk-windows.ps1` builds these into gvsbuild's `gtk-4-1.dll`; docs/BUILD.md "Patched GTK on
Windows" says what each one fixes and how the set goes once GTK has taken them all. This file records
where each one stands upstream, so a new gvsbuild is checked against it.

| Patch | Upstream |
| --- | --- |
| `0001-gdk-win32-no-null-tsf-sink.patch` | Not upstream, no GTK issue or merge request. Nothing keeps it out: a NULL check in `gdk/win32/gdkwin32misc.c`, still needed on GTK's main. |
| `0002-gdk-win32-no-blur-behind-without-composition.patch` | Not upstream, no merge request. Nothing keeps it out: one more condition in `gdk_win32_surface_enable_transparency()`, still needed on GTK's main. The nearest upstream report, [gtk#2327](https://gitlab.gnome.org/GNOME/gtk/-/work_items/2327), is GTK 3's version of the same assumption (composition is always on). |
| `0003-gdk-win32-popup-without-monitor.patch` | Not upstream, no GTK issue or merge request. Nothing keeps it out, but upstream may prefer another fallback than the parent surface for a display without monitors; still needed on GTK's main. |

Checked on 2026-12-10 against GTK's main and gitlab.gnome.org's issues and merge requests (searched for
the functions each patch touches). None is opened upstream from here yet; when one is, link it in this table,
and delete the patch once a gvsbuild release carries the fix (the script then reports it no longer applies).
