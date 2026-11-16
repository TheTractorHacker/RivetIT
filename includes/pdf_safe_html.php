<?php

declare(strict_types=1);

/**
 * HTML that is about to be handed to TCPDF::writeHTML() (IT-DS-twin-R8 / R28).
 *
 * TCPDF fetches every URL it finds while rendering: <img src>, <link type="text/css" href>, and (through the CSS it reads) url()/@import. Stored document
 * HTML can come from a customer-portal contact or from before the portal purifier existed, so an export must not trust it. A regex over the tag text is
 * not enough: TCPDF keeps the LAST of two duplicate `src` attributes while a "first src" check sees the first, a `data-src`/`title='src="..."'` decoy
 * fools substring matching, and a <link> tag is never an <img>. This works on the PARSED document instead (DOMDocument), so there is exactly one value per
 * attribute, and re-serialises only what is on the allow-list:
 *   - elements that load or run something are dropped with their content (script, style, link, iframe, object, embed, svg, math, meta, base, head, form
 *     controls, audio/video/source/picture, canvas, frame*, tcpdf);
 *   - an <img> keeps ONLY src (a data:image/png|jpeg|gif|webp;base64 payload, or a local /uploads/... path with no "..", no scheme, no host), width,
 *     height and alt; anything else makes the image vanish;
 *   - every other attribute is removed except a small presentational set; style is kept only when it carries no url(), @import, expression, behavior
 *     or backslash escape; href survives only as http(s)/mailto/#fragment (TCPDF never fetches an anchor); background/srcset/poster/data-* never survive.
 */
function rivetPdfSafeHtml(string $html): string
{
    if (trim($html) === '') {
        return '';
    }
    $dropTags = ['script', 'style', 'link', 'iframe', 'object', 'embed', 'svg', 'math', 'meta', 'base', 'head', 'title', 'form', 'input', 'button', 'select',
        'textarea', 'option', 'audio', 'video', 'source', 'track', 'picture', 'canvas', 'frame', 'frameset', 'noscript', 'template', 'tcpdf', 'applet', 'bgsound',
        'image', 'use', 'foreignobject', 'xml'];
    $keepAttrs = ['width', 'height', 'align', 'valign', 'colspan', 'rowspan', 'cellpadding', 'cellspacing', 'border', 'bgcolor', 'color', 'size', 'face',
        'dir', 'lang', 'start', 'type', 'alt', 'title', 'nowrap', 'scope', 'span', 'cols', 'rows', 'class'];

    // (IT-DS-twin-RR7) The fragment is wrapped in <html><body>: a stray </body> or </html> (or a second <body>/<html>) inside the user's HTML
    // would end the wrapper early and everything after it would silently vanish. The wrapper tags are ours, so the user's are removed.
    $html = (string) preg_replace('~</?(?:html|body)\b[^>]*>~i', '', $html);

    // (IR4) libxml parses xmp, plaintext, noembed, noframes (and iframe, noscript, template, textarea, title, style, script) as RAW TEXT: the
    // markup inside never becomes elements, so walk() cannot see it, saveHTML() writes it back verbatim and TCPDF's regex passes then fetch the
    // <img src> / <link href> found inside. Remove each of these elements together with their content BEFORE the parse. An unclosed one (and
    // <plaintext>, which has no end tag) swallows the rest of the document, exactly as a browser would, so it is removed to the end. Repeat until
    // stable so a fragment cannot be rebuilt out of the pieces left around a removed element.
    $rawText = 'xmp|plaintext|noembed|noframes|iframe|noscript|template|textarea|title|style|script|listing|math|svg';
    do {
        $before = $html;
        $html = (string) preg_replace('~<\s*(' . $rawText . ')\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*>.*?(?:<\s*/\s*\1\b[^>]*>|\z)~is', '', $html);
        $html = (string) preg_replace('~<\s*/?\s*(?:' . $rawText . ')\b[^>]*>?~i', '', $html);
    } while ($html !== $before);

    $prev = libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>', LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($prev);

    $safeSrc = static function (string $src): bool {
        $src = trim($src);
        if (preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=\s]+$#i', $src) === 1) {
            return true;
        }
        // A local upload only: absolute path, no scheme, no host, no traversal (also not percent-encoded), no control characters.
        return preg_match('#^/uploads/[A-Za-z0-9._/-]+$#', $src) === 1 && !str_contains($src, '..') && !str_contains($src, '//');
    };
    $safeStyle = static function (string $style): bool {
        return preg_match('/url\s*\(|@import|expression\s*\(|behaviou?r|javascript:|\\\\|\/\*|-moz-binding|image-set|src\s*\(/i', $style) !== 1;
    };

    $walk = static function (DOMNode $node) use (&$walk, $dropTags, $keepAttrs, $safeSrc, $safeStyle): void {
        $children = [];
        foreach ($node->childNodes as $c) {
            $children[] = $c;
        }
        foreach ($children as $child) {
            if ($child instanceof DOMComment || $child instanceof DOMProcessingInstruction || $child instanceof DOMDocumentType) {
                $node->removeChild($child);
                continue;
            }
            if (!($child instanceof DOMElement)) {
                continue;
            }
            $tag = strtolower($child->localName ?? $child->nodeName);
            if (in_array($tag, $dropTags, true) || str_contains($child->nodeName, ':')) {
                $node->removeChild($child);
                continue;
            }
            if ($tag === 'img') {
                $src = $child->getAttribute('src');   // exactly one value: the parser already collapsed duplicates
                if (!$safeSrc($src)) {
                    $node->removeChild($child);
                    continue;
                }
            }
            $names = [];
            foreach ($child->attributes as $a) {
                $names[] = $a->nodeName;
            }
            foreach ($names as $name) {
                $lname = strtolower($name);
                $val = $child->getAttribute($name);
                $keep = false;
                // (IT-DS-twin-RR8) libxml writes < and > in an attribute value out unescaped, and TCPDF's regex pre-pass (<style>, <cssarray>,
                // <link>) reads the raw string ignoring quotes: no kept attribute may carry them.
                if (str_contains($val, '<') || str_contains($val, '>')) {
                    $child->removeAttribute($name);
                    continue;
                }
                if ($lname === 'src') {
                    $keep = $tag === 'img';
                } elseif ($lname === 'style') {
                    $keep = $safeStyle($val);
                } elseif ($lname === 'href') {
                    $keep = $tag === 'a' && preg_match('#^(https?://|mailto:|tel:|\#)[^<>"\'`\s]*$#i', trim($val)) === 1;
                } else {
                    $keep = in_array($lname, $keepAttrs, true);
                }
                if (!$keep) {
                    $child->removeAttribute($name);
                }
            }
            $walk($child);
        }
    };
    $body = $dom->getElementsByTagName('body')->item(0);
    if (!$body instanceof DOMElement) {
        return '';
    }
    $walk($body);

    $out = '';
    foreach ($body->childNodes as $c) {
        $out .= $dom->saveHTML($c);
    }

    // Last guard: text nodes are re-escaped by saveHTML(), so a literal <link / <style / raw-text opener left in the output would be a real tag.
    if (preg_match('~<\s*(?:link|style|script|' . $rawText . ')\b~i', $out) === 1) {
        return '';
    }

    return $out;
}
