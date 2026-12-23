<?php

/**
 * Regenerates the status column of docs/GTK3-MAP.md from the stub files.
 *
 * Run by gen/gir.php --install (and therefore checked by ./ci.sh --only=gen). A row whose
 * "GTK 4 replacement" cell starts with a class in backticks gets ✅ when every class in backticks
 * there is declared in a stub, 🟡 when some are, ❌ when none is. Rows marked ⛔ / 🧩 / 🚫 and rows
 * whose replacement is not a class name (a method, a mechanism) stay as written. Notes are never
 * touched. 🚫 is an exclusion by design (docs/DESIGN.md): the replacement cell starts with the
 * excluded class in backticks, the one the row's first cell names, no class it names may be
 * declared, and GTK 4's GIR must mark every class of the first cell deprecated. A ⛔ row's first
 * cell names no class that GTK 4's GIR has. Else the run fails.
 *
 *   php gen/map-status.php            # rewrite docs/GTK3-MAP.md in place
 *   php gen/map-status.php --check    # exit 1 when the file would change
 *   php gen/map-status.php --map=F    # work on F instead of docs/GTK3-MAP.md (tests)
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$mapPath = "$root/docs/GTK3-MAP.md";
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--map=')) {
        $mapPath = substr($arg, 6);
    } elseif ($arg !== '--check' && $arg !== $argv[0]) {
        fwrite(STDERR, "map-status.php: unknown argument $arg\n");
        exit(2);
    }
}

$declared = [];
/** @var array<string, int> $perNamespace names declared per generated namespace stub */
$perNamespace = [];
$handWritten = 0;
foreach (array_merge(["$root/src/gtk4.stub.php"], glob("$root/src/*/*.stub.php") ?: []) as $stub) {
    $src = file_get_contents($stub);
    if ($src === false) {
        throw new RuntimeException("cannot read $stub");
    }
    $found = preg_match_all('/^\s*(?:final\s+)?(?:class|interface|enum)\s+([A-Za-z0-9_]+)/m', $src, $m) > 0
        ? $m[1]
        : [];
    foreach ($found as $name) {
        $declared[] = $name;
    }
    if (basename($stub) === 'gtk4.stub.php') {
        $handWritten += count($found);
    } else {
        $perNamespace[basename(dirname($stub))] = count($found);
    }
}
arsort($perNamespace);
sort($declared);
$declared = array_values(array_unique($declared));
$isDeclared = array_fill_keys($declared, true);

// Every type of GTK 4's Gtk and Gdk GIR, by C name: true when it is deprecated. Holds ⛔ and 🚫 to the legend.
require_once __DIR__ . '/gir/config.php';
require_once __DIR__ . '/gir/loader.php';
$inGtk4 = [];
foreach (['Gtk-4.0', 'Gdk-4.0'] as $ns) {
    $file = PhpGtk4\Gen\Gir::locate($ns);
    $gir = $file === null ? false : file_get_contents($file);
    if ($gir === false) {
        throw new RuntimeException("$ns.gir not found in " . implode(', ', PhpGtk4\Gen\GIR_DIRS) . ' (gir1.2-gtk-4.0)');
    }
    preg_match_all('/<(?:class|record|interface|union|enumeration|bitfield)\s([^>]*)>/', $gir, $m);
    foreach ($m[1] as $attributes) {
        if (preg_match('/\bc:type="([A-Za-z0-9]+)"/', $attributes, $type) === 1) {
            $inGtk4[$type[1]] = str_contains($attributes, 'deprecated="1"');
        }
    }
}

$text = file_get_contents($mapPath);
if ($text === false) {
    throw new RuntimeException("cannot read $mapPath");
}

/**
 * Applies one replacement that must happen. A pattern that stops matching - because the text it
 * anchors on was rewrapped or reworded - used to leave the document silently unchanged, which is
 * how the class list below stayed frozen while the stubs grew past it; the --check gate saw
 * nothing, because the "new" text was the old text.
 */
$replaceOnce = static function (
    string $pattern,
    string $replacement,
    string $subject,
    string $what,
) use ($mapPath): string {
    $out = preg_replace_callback($pattern, static fn(): string => $replacement, $subject, 1, $done);
    if ($out === null) {
        throw new RuntimeException("$what: " . preg_last_error_msg());
    }
    if ($done !== 1) {
        throw new RuntimeException("$what: nothing in $mapPath matches $pattern");
    }
    return $out;
};

$marks = ['✅', '🟡', '❌'];
$counts = ['✅' => 0, '🟡' => 0, '❌' => 0, '🚫' => 0, '⛔' => 0, '🧩' => 0];
$lines = explode("\n", $text);
foreach ($lines as $i => $line) {
    if (!str_starts_with($line, '| ')) {
        continue;
    }
    $cells = explode('|', $line);
    $status = null;
    foreach ($cells as $k => $cell) {
        if (isset($counts[trim($cell)])) {
            $status = $k;
            break;
        }
    }
    if ($status === null || $status < 2) {
        continue;
    }
    $mark = trim($cells[$status]);
    $newInGtk4 = trim($cells[1]) === '—'; // no php-gtk3 counterpart: hand-maintained row
    if (in_array($mark, $marks, true) && !$newInGtk4) {
        $replacement = trim($cells[$status - 1]);
        preg_match_all('/`([A-Z][A-Za-z0-9]+)`/', $replacement, $m);
        $classes = $m[1];
        if ($classes !== [] && preg_match('/^`[A-Z][A-Za-z0-9]+`/', $replacement) === 1) {
            $have = count(array_filter($classes, static fn(string $c): bool => isset($isDeclared[$c])));
            $mark = $have === count($classes) ? '✅' : ($have > 0 ? '🟡' : '❌');
            $cells[$status] = " $mark ";
            $lines[$i] = implode('|', $cells);
        }
    }
    $where = "$mapPath:" . ($i + 1);
    preg_match_all('/`([A-Z][A-Za-z0-9]+)`/', $cells[1], $own);
    if ($mark === '⛔') {
        foreach ($own[1] as $class) {
            if (isset($inGtk4[$class])) {
                throw new RuntimeException("$where: $class is marked ⛔ removed but GTK 4's GIR has it");
            }
        }
    }
    if ($mark === '🚫') {
        $replacement = trim($cells[$status - 1]);
        if (preg_match('/^`([A-Z][A-Za-z0-9]+)`/', $replacement, $first) !== 1) {
            throw new RuntimeException("$where: a 🚫 row names the excluded class in backticks first");
        }
        $excluded = preg_match('/^\s*`([A-Z][A-Za-z0-9]+)`/', $cells[1], $lead) === 1 ? $lead[1] : '(none)';
        if ($first[1] !== $excluded) {
            throw new RuntimeException("$where: a 🚫 row names $first[1] first, not the excluded $excluded");
        }
        preg_match_all('/`([A-Z][A-Za-z0-9]+)`/', $replacement, $m);
        foreach ($m[1] as $class) {
            if (isset($isDeclared[$class])) {
                throw new RuntimeException("$where: $class is marked 🚫 excluded but declared in a stub");
            }
        }
        foreach ($own[1] as $class) {
            if (!($inGtk4[$class] ?? false)) {
                $why = isset($inGtk4[$class]) ? 'GTK 4 does not deprecate it' : 'GTK 4 has no such class (⛔)';
                throw new RuntimeException("$where: $class is marked 🚫 excluded but $why");
            }
        }
    }
    $counts[$mark]++;
}
$text = implode("\n", $lines);

// The date is part of the file and `./ci.sh --only=gen` compares a fresh run with what is
// committed, so a stamp that follows the calendar fails CI on the first day after the file was
// last written - it did, on 2026-09-07. Keep the date the file carries while building, and
// advance it below only when something else in the file really changed.
$today = date('Y-m-d');
$stamp = preg_match('/^Status column regenerated (\d{4}-\d{2}-\d{2})/m', $text, $m) === 1 ? $m[1] : $today;
$listStamp = preg_match('/^php-gtk4 currently declares \((\d{4}-\d{2}-\d{2})[,)]/m', $text, $m) === 1
    ? $m[1]
    : $today;
$text = $replaceOnce(
    '/^(?:Generated \d{4}-\d{2}-\d{2}\.|Status column regenerated \d{4}-\d{2}-\d{2}).*(?:\n.*may lag\.)?$/m',
    "Status column regenerated $stamp by `gen/map-status.php` (run by `gen/gir.php --install`);\n" .
    'the notes are hand-written and may lag.',
    $text,
    'header stamp',
);
$text = $replaceOnce(
    '/^\| ✅ implemented \| \d+ \|/m',
    "| ✅ implemented | {$counts['✅']} |",
    $text,
    'implemented count',
);
$text = $replaceOnce('/^\| 🟡 partial \| \d+ \|/m', "| 🟡 partial | {$counts['🟡']} |", $text, 'partial count');
$text = $replaceOnce(
    '/^\| ❌ to port \(GTK 4 equivalent exists\) \| ~?\d+ \|/m',
    "| ❌ to port (GTK 4 equivalent exists) | {$counts['❌']} |",
    $text,
    'to-port count',
);
$text = $replaceOnce(
    '/^\| 🚫 excluded by design \(deprecated in GTK 4\) \| \d+ \|/m',
    "| 🚫 excluded by design (deprecated in GTK 4) | {$counts['🚫']} |",
    $text,
    'excluded count',
);
$text = $replaceOnce(
    '/^\| ⛔ removed in GTK 4 \| ~?\d+ \|/m',
    "| ⛔ removed in GTK 4 | {$counts['⛔']} |",
    $text,
    'removed count',
);
$text = $replaceOnce(
    '/^\| 🧩 out of scope \/ later milestone \| ~?\d+ \|/m',
    "| 🧩 out of scope / later milestone | {$counts['🧩']} |",
    $text,
    'out-of-scope count',
);

// Naming every declared class here was readable at 65 of them and is noise at ten times that, so
// the paragraph carries the shape of the surface - hand-written against generated, per namespace -
// and points at the stub for the names themselves.
$namespaces = [];
foreach ($perNamespace as $ns => $n) {
    $namespaces[] = "$ns ($n)";
}
$list = 'php-gtk4 currently declares (' . $listStamp . ') ' . count($declared) .
    " classes, interfaces and enums: $handWritten hand-written (`src/gtk4.stub.php`) and " .
    (count($declared) - $handWritten) . ' generated - ' . implode(', ', $namespaces) .
    '. `stubs/gtk4.php` has the names.';
$text = $replaceOnce(
    '/^php-gtk4 currently (?:registers|declares) \(.*?`stubs\/gtk4\.php`\shas\sthe\snames\./ms',
    wordwrap($list, 110, "\n", false),
    $text,
    'declared-class summary',
);

$check = in_array('--check', $argv ?? [], true);
$old = file_get_contents($mapPath);
if ($old === $text) {
    echo "$mapPath up to date\n";
    exit(0);
}
// Something else changed, so the file really is regenerated today: now the dates advance.
$text = $replaceOnce(
    '/^Status column regenerated \d{4}-\d{2}-\d{2}/m',
    "Status column regenerated $today",
    $text,
    'header date',
);
$text = $replaceOnce(
    '/^php-gtk4 currently declares \(\d{4}-\d{2}-\d{2}\)/m',
    "php-gtk4 currently declares ($today)",
    $text,
    'summary date',
);
if ($old === $text) {
    echo "$mapPath up to date\n";
    exit(0);
}
if ($check) {
    fwrite(STDERR, "$mapPath status column is stale (run php gen/map-status.php)\n");
    exit(1);
}
file_put_contents($mapPath, $text);
echo "$mapPath rewritten\n";
