<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/** Free text for the PDFs: keeps Latin lines left-to-right inside right-to-left pages. */
final class PdfText
{
    /**
     * Each line without Arabic letters is wrapped in its own `<bdo dir="ltr">`.
     * Line breaks stay outside the bdo: mPDF does not grow a row for a `<br>` inside it.
     */
    public static function ltrIfLatin(?string $text): HtmlString
    {
        return new HtmlString(implode('<br />', array_map(
            fn (string $line) => preg_match('/\p{Arabic}/u', $line) === 0 ? '<bdo dir="ltr">'.e($line).'</bdo>' : e($line),
            preg_split('/\r\n|\r|\n/', (string) $text)
        )));
    }

    /** "from … to …" in the UI language with each date kept left-to-right inside RTL text. */
    public static function dateRange(string $from, string $to): HtmlString
    {
        return new HtmlString(strtr(UiLang::get('coach.money.period_range'), [
            '{from}' => '<bdo dir="ltr">'.e($from).'</bdo>',
            '{to}' => '<bdo dir="ltr">'.e($to).'</bdo>',
        ]));
    }

    /** Free text with every YYYY-MM-DD date kept left-to-right (mPDF ignores LRM marks). */
    public static function ltrDates(string $text): HtmlString
    {
        return new HtmlString(preg_replace('/\x{200E}?(\d{4}-\d{2}-\d{2})\x{200E}?/u', '<bdo dir="ltr">$1</bdo>', e($text)));
    }
}
