<?php

declare(strict_types=1);

/*
 * Text GTK's CSS parser could not survive, handed to GTK through the call $argv[1] names (CssTest
 * runs this in a child process): nested 100 000 blocks deep, GTK's parser recursed off the C
 * stack (a SIGSEGV); ending in a cut-off UTF-8 character ("-truncated"), its tokenizer read past
 * the end of the buffer and never stopped. Prints what the call answered.
 */

use Gtk4\GskRenderNode;
use Gtk4\Gtk;
use Gtk4\GtkCssProvider;

Gtk::init();
$depth = 100_000;
$css = 'label { margin: ' . str_repeat('calc(', $depth) . '1px' . str_repeat(')', $depth) . '; }';
try {
    switch ($argv[1] ?? '') {
        case 'load_from_string':
            new GtkCssProvider()->load_from_string($css);
            break;
        case 'load_from_bytes':
            new GtkCssProvider()->load_from_bytes($css);
            break;
        case 'deserialize':
            GskRenderNode::deserialize(
                str_repeat('opacity { child: ', $depth) . 'color { }' . str_repeat(' }', $depth),
            );
            break;
        case 'load_from_bytes-truncated':
            new GtkCssProvider()->load_from_bytes("a { b: c; }\xF0");
            break;
        case 'deserialize-truncated':
            GskRenderNode::deserialize("\xF0");
            break;
        default:
            exit(2);
    }
    echo "accepted\n";
} catch (ValueError $e) {
    echo $e->getMessage(), "\n";
}
