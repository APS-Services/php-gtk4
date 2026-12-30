<?php

declare(strict_types=1);

namespace PhpGtk4\Examples;

use Gtk4\GdkRGBA;
use Gtk4\GrapheneRect;
use Gtk4\GtkBox;
use Gtk4\GtkButton;
use Gtk4\GtkOrientation;
use Gtk4\GtkPicture;
use Gtk4\GtkPrintContext;
use Gtk4\GtkPrintOperation;
use Gtk4\GtkPrintOperationAction;
use Gtk4\GtkPrintOperationPreview;
use Gtk4\GtkSnapshot;
use Gtk4\GtkUnit;
use Gtk4\GtkWidget;
use Gtk4\GtkWindow;

/*
 * Gtk4\GtkPrintOperationPreview - a print preview the application draws itself.
 *
 * run(Preview) emits `preview`; a handler that returns true takes the preview over (false leaves
 * it to GTK, which renders a file and starts the program the `gtk-print-preview-command` setting
 * names, evince by default). The preview it is handed is the operation itself. From the `ready`
 * signal on, render_page() makes the operation emit draw-page into whatever cairo context the
 * print context holds - here one snapshot per page, turned into a paintable and shown in a
 * GtkPicture - and end_preview() finishes the operation. The draw-page handler is the one that
 * prints: a preview and the paper cannot drift apart.
 *
 *   bin/php-gtk4 examples/demo.php GtkPrintOperationPreview
 */

require_once __DIR__ . '/bootstrap.php';

return Demo::page(
    'GtkPrintOperationPreview',
    'a print preview the application draws itself',
    function (GtkWindow $win): GtkWidget {
        $sheets = new GtkBox(GtkOrientation::Horizontal, 12);
        $sheets->set_homogeneous(true);
        $sheets->set_vexpand(true);

        $preview = GtkButton::new_with_label('preview 3 pages (ACTION_PREVIEW)');
        $preview->connect('clicked', static function () use ($sheets): void {
            while (($old = $sheets->get_first_child()) !== null) {
                $sheets->remove($old);
            }
            $op = new GtkPrintOperation();
            $op->set_n_pages(3);
            $op->set_unit(GtkUnit::Points);
            $op->set_allow_async(true);
            $op->connect('draw-page', static function (
                GtkPrintOperation $o,
                GtkPrintContext $ctx,
                int $page,
            ): void {
                $cr = $ctx->get_cairo_context();
                $width = $ctx->get_width();
                $height = $ctx->get_height();
                $cr->set_source_color(new GdkRGBA(Demo::INK));
                $cr->set_font_size($height / 14);
                $cr->move_to($width / 12, $height / 8);
                $cr->show_text(sprintf('page %d of 3', $page + 1));
                $cr->set_source_color(new GdkRGBA($page % 2 === 0 ? Demo::ACCENT : Demo::GOOD));
                $cr->rectangle($width / 12, $height / 4, $width * 10 / 12 * ($page + 1) / 3, $height / 10);
                $cr->fill();
            });
            // true: this handler shows the preview. Nothing can be rendered yet.
            $op->connect('preview', static fn(): bool => true);
            $op->connect('ready', static function (
                GtkPrintOperationPreview $o,
                GtkPrintContext $ctx,
            ) use ($sheets): void {
                $setup = $ctx->get_page_setup();
                $paper = GrapheneRect::alloc()->init(
                    0.0,
                    0.0,
                    (float) $setup->get_paper_width(GtkUnit::Points),
                    (float) $setup->get_paper_height(GtkUnit::Points),
                );
                for ($page = 0; $page < 3; $page++) {
                    if (!$o->is_selected($page)) {
                        continue;
                    }
                    $snapshot = new GtkSnapshot();
                    $snapshot->append_color(new GdkRGBA(Demo::PAPER), $paper);
                    $ctx->set_cairo_context($snapshot->append_cairo($paper), 72.0, 72.0);
                    $o->render_page($page);
                    $sheets->append(GtkPicture::new_for_paintable($snapshot->to_paintable(null)));
                }
                $o->end_preview();
                Demo::status('three pages rendered by draw-page, shown as paintables');
            });
            $op->run(GtkPrintOperationAction::Preview, null);
        });

        $page = new GtkBox(GtkOrientation::Vertical, 12);
        $page->append($sheets);
        $page->append($preview);
        Demo::status('the button runs a print operation whose preview this page draws');
        return $page;
    },
    520,
    340,
);
