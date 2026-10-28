# TH Sarabun New (SIPA) — patched for mPDF

Files: `THSarabunNew.ttf`, `THSarabunNew-Bold.ttf`, `THSarabunNew-Italic.ttf`,
`THSarabunNew-BoldItalic.ttf` (font family "TH Sarabun New" / สพฐ. 13 ฟอนต์แห่งชาติ).

Registered for osTicket PDF output in `include/class.pdf.php` as the mPDF family
`sarabunnew` and used by `include/staff/templates/ticket-jobreport.tmpl.php`.

## Why the files differ from the upstream SIPA release

Upstream TH Sarabun New has no glyphs for a few codepoints that mPDF / ICU emit,
which rendered as missing-glyph boxes (tofu) in the Job Report PDF:

| codepoint | who emits it | fix applied |
|---|---|---|
| U+200B ZERO WIDTH SPACE | mPDF's Thai shaper (`Otl.php`) inserts it at Thai word boundaries for line breaking (mPDF's own Thai font `Garuda.ttf` contains it) | new empty glyph `uni200B`, advance width 0 |
| U+202F NARROW NO-BREAK SPACE | ICU `IntlDateFormatter` puts it before AM/PM → every date/time showed a box | cmap alias → `space` glyph |
| U+2002 / U+2003 / U+2007 / U+2009 | various space entities in HTML | cmap alias → `space` glyph |

Only the `cmap` table and one extra empty glyph were touched; outlines, metrics,
kerning and OpenType (Thai) tables are untouched. Patch generated with fontTools.

Verify a rendered PDF (must list `THSarabunNew` and show no boxes):

```bash
pdffonts job.pdf          # MPDFAA+THSarabunNew / -Bold
pdftotext -layout job.pdf | head -20
```
