#Requires -Version 7
<#
.SYNOPSIS
    Rebuilds gvsbuild's gtk-4-1.dll with the patches in .github/gtk-patches.

.DESCRIPTION
    GTK itself has bugs php-gtk4 cannot work around from its own code; .github/gtk-patches holds the
    fixes (docs/BUILD.md "Patched GTK on Windows" says why each is there). This script rebuilds the
    one DLL they touch from exactly the GTK gvsbuild built it from: gvsbuild's recipe at the given
    version (read from the commit of its tag, -GvsbuildCommit: a tag can be moved) names the GTK
    version, the hash of its tarball, gvsbuild's own patches of it (applied first) and its meson
    options, and the build links against the headers and import libraries of
    the gvsbuild tree in -GtkRoot, with gvsbuild's build type (debugoptimized: GTK keeps its cast
    checks and assertions) and /Brepro (no time stamp).

    Needs Visual Studio (-VsVersion, 2022 by default) with the C++ tools, Python 3 on PATH and Git for Windows (its patch.exe);
    meson and ninja are installed into a virtual environment in -WorkDir, pinned by version and hash in
    bin/build-gtk-windows-requirements.txt.

.EXAMPLE
    bin\build-gtk-windows.ps1 -GtkRoot C:\gtk -GvsbuildVersion 2026.12.0 -GvsbuildCommit 9c5bf707fba325fc4c8b25eebcacc19a825c7730 -Out C:\gtk-patched\gtk-4-1.dll
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory)] [string] $GtkRoot,
    [Parameter(Mandatory)] [ValidatePattern('^\d{4}\.\d+\.\d+$')] [string] $GvsbuildVersion,
    [Parameter(Mandatory)] [ValidatePattern('^[0-9a-f]{40}$')] [string] $GvsbuildCommit,
    [Parameter(Mandatory)] [string] $Out,
    [string] $Patches = (Join-Path $PSScriptRoot '..\.github\gtk-patches'),
    # The Visual Studio series (vswhere range): a DLL from a newer MSVC needs a Visual C++ runtime at
    # least as new, so it is built with the series of the PHP it runs with, 2022 for PHP 8.5
    [string] $VsVersion = '[17.0,18.0)',
    # Short: the object paths below it get long, and cl.exe still meets MAX_PATH
    [string] $WorkDir = (Join-Path ([IO.Path]::GetTempPath()) 'gtkb')
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
$PSNativeCommandUseErrorActionPreference = $false
$ProgressPreference = 'SilentlyContinue'

# The build tools, pinned so that a rebuild of the same inputs uses the same generator
$requirements = Join-Path $PSScriptRoot 'build-gtk-windows-requirements.txt'

function Fetch($url, $dest) {
    curl.exe -fsSL --retry 3 --max-time 600 -o $dest $url
    if ($LASTEXITCODE -ne 0) { throw "download failed: $url" }
}

$ours = @(Get-ChildItem $Patches -Filter *.patch | Sort-Object Name)
if (-not $ours) { throw "no patches in $Patches" }
if (-not (Test-Path "$GtkRoot\bin\gtk-4-1.dll") -or -not (Test-Path "$GtkRoot\lib\pkgconfig")) {
    throw "$GtkRoot is not an unpacked gvsbuild GTK 4 tree"
}
if (Test-Path $WorkDir) { Remove-Item -Recurse -Force $WorkDir }
New-Item -ItemType Directory $WorkDir | Out-Null

# gvsbuild's recipe of GTK 4 at that version, from the commit its tag named when it was pinned. All of
# patches: it has a gtk4 folder only while the recipe patches GTK 4 (2026.12.0 has none)
$recipeZip = Join-Path $WorkDir 'gvsbuild-src.zip'
Fetch "https://github.com/wingtk/gvsbuild/archive/$GvsbuildCommit.zip" $recipeZip
& "$env:SystemRoot\System32\tar.exe" -xf $recipeZip -C $WorkDir "gvsbuild-$GvsbuildCommit/gvsbuild/projects/gtk.py" "gvsbuild-$GvsbuildCommit/gvsbuild/patches"
if ($LASTEXITCODE -ne 0) { throw "gvsbuild $GvsbuildVersion's source ($GvsbuildCommit) has no gtk.py or patches" }
$recipe = Join-Path $WorkDir "gvsbuild-$GvsbuildCommit\gvsbuild"
$gtkPy = Get-Content "$recipe\projects\gtk.py" -Raw
$gtkClass = [regex]::Match($gtkPy, '(?s)class Gtk4\(.*?(?=\n@project_add|\nclass |\z)').Value
if ($gtkClass -notmatch 'version="(4\.\d+\.\d+)"') { throw "no GTK version in gvsbuild $GvsbuildVersion's Gtk4 recipe" }
$gtkVersion = $Matches[1]
if ($gtkClass -notmatch 'hash="([0-9a-f]{64})"') { throw "no GTK hash in gvsbuild $GvsbuildVersion's Gtk4 recipe" }
$gtkSha = $Matches[1]
$theirs = @([regex]::Matches($gtkClass, '"([^"]+\.patch)"') | ForEach-Object { Join-Path "$recipe\patches\gtk4" $_.Groups[1].Value })
# introspection off: it only adds the typelib, which this build does not ship, and needs g-ir-scanner
$options = @([regex]::Matches($gtkClass, 'add_param\(f?"(-D[^"]+)"\)') | ForEach-Object { $_.Groups[1].Value -replace '\{enable_gi\}', 'disabled' })
if (-not $options -or ($options -match '\{')) { throw "gvsbuild $GvsbuildVersion's Gtk4 options are not in the form this script reads: $($options -join ' ')" }
$built = (Get-Item "$GtkRoot\bin\gtk-4-1.dll").VersionInfo.ProductVersion
if ($built -notlike "$gtkVersion*") { throw "$GtkRoot's gtk-4-1.dll is GTK $built, gvsbuild $GvsbuildVersion's recipe says $gtkVersion" }
Write-Host "GTK $gtkVersion, gvsbuild patches: $(($theirs | Split-Path -Leaf) -join ', '), ours: $($ours.Name -join ', ')"
Write-Host "meson options: $($options -join ' ')"

$tarball = Join-Path $WorkDir 'gtk.tar.xz'
Write-Host "downloading gtk-$gtkVersion.tar.xz"
Fetch "https://download.gnome.org/sources/gtk/$($gtkVersion -replace '\.\d+$', '')/gtk-$gtkVersion.tar.xz" $tarball
if ((Get-FileHash $tarball).Hash -ne $gtkSha) { throw "gtk-$gtkVersion.tar.xz does not match gvsbuild $GvsbuildVersion's hash" }
Write-Host 'unpacking it'
# Python's tarfile, not Windows' tar.exe: on windows-2022 that hung on this .tar.xz until the job's timeout
& python -I -c "import sys, tarfile; tarfile.open(sys.argv[1]).extractall(sys.argv[2], filter='data')" $tarball $WorkDir
if ($LASTEXITCODE -ne 0) { throw "Python could not unpack gtk-$gtkVersion.tar.xz" }
$src = Join-Path $WorkDir 'g'
Move-Item (Join-Path $WorkDir "gtk-$gtkVersion") $src

# gvsbuild applies its patches with GNU patch, which allows fuzz (2 by default); git apply refuses one of
# them. Ours get none: a context a newer GTK has moved fails here instead of patching the wrong spot.
$patchExe = Join-Path (Split-Path (Split-Path (Get-Command git.exe).Source)) 'usr\bin\patch.exe'
if (-not (Test-Path $patchExe)) { throw "no patch.exe next to Git for Windows ($patchExe)" }
foreach ($p in @($theirs) + @($ours.FullName)) {
    Write-Host "applying $(Split-Path $p -Leaf)"
    $mine = $p -in $ours.FullName
    $log = & $patchExe -p1 --batch --forward "--fuzz=$(if ($mine) { 0 } else { 2 })" -d $src -i $p 2>&1
    if ($LASTEXITCODE -ne 0) { throw "$(Split-Path $p -Leaf) does not apply to GTK $gtkVersion$(if ($mine) { ' - if this GTK already has the fix, delete the patch from .github/gtk-patches' })`: $($log -join ' ')" }
}

$venv = Join-Path $WorkDir 'venv'
Write-Host "installing meson and ninja from $requirements"
& python -m venv $venv
if ($LASTEXITCODE -ne 0) { throw 'python -m venv failed: Python 3 has to be on PATH' }
$log = & "$venv\Scripts\python.exe" -m pip install --quiet --disable-pip-version-check --require-hashes -r $requirements 2>&1
if ($LASTEXITCODE -ne 0) { throw "pip could not install meson and ninja: $($log -join ' ')" }

$vs = & "${env:ProgramFiles(x86)}\Microsoft Visual Studio\Installer\vswhere.exe" -products * -version $VsVersion -latest -requires Microsoft.VisualStudio.Component.VC.Tools.x86.x64 -property installationPath
if (-not $vs) { throw "no Visual Studio $VsVersion with the C++ tools" }
# A child cmd gets the compiler's environment; this one stays as it was
$build = Join-Path $WorkDir 'b'
$cmd = Join-Path $WorkDir 'build.cmd'
Set-Content $cmd -Encoding ascii @(
    '@echo off'
    "call `"$vs\VC\Auxiliary\Build\vcvars64.bat`" >nul || exit /b 1"
    "set PATH=$GtkRoot\bin;$venv\Scripts;%PATH%"
    "set PKG_CONFIG=$GtkRoot\bin\pkgconf.exe"
    "set PKG_CONFIG_PATH=$GtkRoot\lib\pkgconfig"
    "set INCLUDE=$GtkRoot\include;%INCLUDE%"
    "set LIB=$GtkRoot\lib;%LIB%"
    "meson setup `"$build`" `"$src`" --prefix `"$GtkRoot`" --buildtype debugoptimized --wrap-mode=nofallback -Dc_args=/Brepro -Dc_link_args=/Brepro $($options -join ' ') || exit /b 2"
    "ninja -C `"$build`" gtk/gtk-4-1.dll || exit /b 3"
)
& cmd.exe /d /c "`"$cmd`""
if ($LASTEXITCODE -ne 0) { throw "GTK $gtkVersion with the patches did not build (exit $LASTEXITCODE)" }

New-Item -ItemType Directory -Force (Split-Path $Out) | Out-Null
Copy-Item "$build\gtk\gtk-4-1.dll" $Out -Force
Write-Host "$Out ($((Get-Item $Out).Length) bytes): GTK $gtkVersion of gvsbuild $GvsbuildVersion with $($ours.Name -join ', ')"
