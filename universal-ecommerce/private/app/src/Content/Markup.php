<?php
declare(strict_types=1);

namespace App\Content;

use App\Appearance\Address;
use App\Catalog\ImageStore;

/**
 * The small safe markup for pages and text blocks. There is no raw HTML anywhere: every piece of text is escaped and only
 * these tags can come out: p, h2, h3, ul, ol, li, strong, em, a, img.
 *
 * What the owner can write:
 *   blank line         ends a paragraph or a list
 *   ## Heading         ### Smaller heading
 *   - item  or  * item  bullet list        1. item  numbered list
 *   **bold**  *italic*  [text](/page-or-https-address)
 *   [image:12]         on a line of its own: picture number 12 from the content images
 *
 * Links must be a path on this shop (starts with a single /) or https://. Anything else is shown as plain text.
 * Input is capped (see the constants) so a huge or deeply "nested" text cannot make the server work for long.
 */
final class Markup
{
    public const MAX_INPUT = 200000;   // bytes read from a body at all
    public const MAX_LINES = 5000;
    public const MAX_LINE = 5000;      // characters of one line that are looked at
    public const BLANK_RE = '/\[NEED:[^\]\n]{0,300}\]/u';

    /** @param (callable(int):?array{src:string,alt:string,width:int,height:int})|null $images looks up a content image by id */
    public static function render(string $src, ?callable $images = null): string
    {
        $out = [];
        foreach (self::blocks($src) as $b) {
            switch ($b['t']) {
                case 'h2':
                case 'h3':
                    $out[] = '<' . $b['t'] . '>' . self::inline($b['x']) . '</' . $b['t'] . '>';
                    break;
                case 'p':
                    $out[] = '<p>' . self::inline($b['x']) . '</p>';
                    break;
                case 'ul':
                case 'ol':
                    $li = '';
                    foreach ($b['items'] as $item) {
                        $li .= '<li>' . self::inline($item) . '</li>';
                    }
                    $out[] = '<' . $b['t'] . '>' . $li . '</' . $b['t'] . '>';
                    break;
                case 'img':
                    $img = $images === null ? null : $images($b['id']);
                    $imgSrc = is_array($img) ? (string) ($img['src'] ?? '') : '';
                    if ($imgSrc !== '' && str_starts_with($imgSrc, '/uploads/') && ImageStore::isStoredPath(substr($imgSrc, 9))) {
                        $out[] = '<img src="' . self::esc($imgSrc) . '" alt="' . self::esc((string) ($img['alt'] ?? '')) . '" width="' . (int) ($img['width'] ?? 0) . '" height="' . (int) ($img['height'] ?? 0) . '" loading="lazy">';
                    }
                    break;
            }
        }
        return implode("\n", $out);
    }

    /** Plain text for meta descriptions: no markers, no tags, one line, cut at a word end. */
    public static function plainText(string $src, int $max = 160): string
    {
        $parts = [];
        foreach (self::blocks($src) as $b) {
            if ($b['t'] === 'img') {
                continue;
            }
            $texts = isset($b['items']) ? $b['items'] : [$b['x']];
            foreach ($texts as $t) {
                $parts[] = self::stripInline($t);
            }
        }
        $s = trim((string) preg_replace('/\s+/u', ' ', str_replace(['<', '>'], '', implode(' ', $parts))));
        if ($max > 0 && mb_strlen($s) > $max) {
            $cut = mb_substr($s, 0, $max);
            $sp = mb_strrpos($cut, ' ');
            $s = rtrim($sp !== false && $sp > $max * 0.6 ? mb_substr($cut, 0, $sp) : $cut, " ,.;:-") . '…';
        }
        return $s;
    }

    /** @return string[] the [NEED: ...] blanks still in the text */
    public static function blanks(string $src): array
    {
        $src = self::clean($src);
        return preg_match_all(self::BLANK_RE, $src, $m) ? array_values(array_unique($m[0])) : [];
    }

    /** @return int[] ids of the content images used by [image:N] lines */
    public static function imageIds(string $src): array
    {
        $ids = [];
        foreach (self::blocks($src) as $b) {
            if ($b['t'] === 'img') {
                $ids[$b['id']] = true;
            }
        }
        return array_keys($ids);
    }

    // ---- parsing ---------------------------------------------------------------------------------------------------

    /** Make the input safe to look at: bounded, valid UTF-8, no control characters, "\n" line ends. */
    private static function clean(string $src): string
    {
        if (strlen($src) > self::MAX_INPUT) {
            $src = mb_strcut($src, 0, self::MAX_INPUT, 'UTF-8');
        }
        if (!mb_check_encoding($src, 'UTF-8')) {
            $src = mb_convert_encoding($src, 'UTF-8', 'UTF-8');
        }
        $src = str_replace(["\r\n", "\r"], "\n", $src);
        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $src);
    }

    /** @return list<array<string,mixed>> */
    private static function blocks(string $src): array
    {
        $lines = array_slice(explode("\n", self::clean($src)), 0, self::MAX_LINES);
        $blocks = [];
        $para = [];
        $list = null; // ['t' => 'ul'|'ol', 'items' => []]
        $flush = function () use (&$blocks, &$para, &$list): void {
            if ($para) {
                $blocks[] = ['t' => 'p', 'x' => implode(' ', $para)];
                $para = [];
            }
            if ($list !== null) {
                $blocks[] = $list;
                $list = null;
            }
        };
        foreach ($lines as $line) {
            $line = mb_substr(rtrim($line), 0, self::MAX_LINE);
            $trim = trim($line);
            if ($trim === '') {
                $flush();
            } elseif (preg_match('/^(#{2,3}) (\S.{0,199})$/u', $trim, $m)) {
                $flush();
                $blocks[] = ['t' => strlen($m[1]) === 2 ? 'h2' : 'h3', 'x' => trim($m[2])];
            } elseif (preg_match('/^\[image:([1-9][0-9]{0,17})\]$/D', $trim, $m)) {
                $flush();
                $blocks[] = ['t' => 'img', 'id' => (int) $m[1]];
            } elseif (preg_match('/^[-*] (\S.*)$/u', $trim, $m)) {
                if ($list === null || $list['t'] !== 'ul') {
                    $flush();
                    $list = ['t' => 'ul', 'items' => []];
                }
                $list['items'][] = $m[1];
            } elseif (preg_match('/^[0-9]{1,3}[.)] (\S.*)$/u', $trim, $m)) {
                if ($list === null || $list['t'] !== 'ol') {
                    $flush();
                    $list = ['t' => 'ol', 'items' => []];
                }
                $list['items'][] = $m[1];
            } else {
                if ($list !== null) {
                    $flush();
                }
                $para[] = $trim;
            }
        }
        $flush();
        return $blocks;
    }

    // ---- inline text -----------------------------------------------------------------------------------------------

    // The address may hold one level of brackets, so [text](javascript:alert(1)) is seen as a link and refused below
    // (only its words are kept). Without that, a refused address would survive as literal [text](...) in the page.
    private const LINK_RE = '/\[([^\[\]\n]{1,200})\]\(((?:[^()\s]|\([^()\s]*\)){1,300})\)/u';

    private static function inline(string $t): string
    {
        $t = mb_substr($t, 0, self::MAX_LINE);
        $out = '';
        $pos = 0;
        if (preg_match_all(self::LINK_RE, $t, $all, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            foreach ($all as $hit) {
                $start = $hit[0][1];
                $out .= self::emphasis(substr($t, $pos, $start - $pos));
                $label = $hit[1][0];
                $url = $hit[2][0];
                if (Address::check($url) === null) {
                    $ext = $url[0] !== '/' ? ' rel="noopener noreferrer"' : '';
                    $out .= '<a href="' . self::esc($url) . '"' . $ext . '>' . self::emphasis($label) . '</a>';
                } else {
                    $out .= self::emphasis($label); // a link with an address that is not allowed: only its words are kept
                }
                $pos = $start + strlen($hit[0][0]);
            }
        }
        return $out . self::emphasis(substr($t, $pos));
    }

    /** Escape first, then turn **x** and *x* into tags. The escaped text cannot contain a tag of its own. */
    private static function emphasis(string $s): string
    {
        $e = self::esc($s);
        $e = preg_replace('/\*\*([^*]{1,500})\*\*/u', '<strong>$1</strong>', $e) ?? $e;
        $e = preg_replace('/\*([^*]{1,500})\*/u', '<em>$1</em>', $e) ?? $e;
        return $e;
    }

    private static function stripInline(string $t): string
    {
        $t = mb_substr($t, 0, self::MAX_LINE);
        $t = preg_replace(self::LINK_RE, '$1', $t) ?? $t;
        return str_replace('*', '', $t);
    }

    private static function esc(string $s): string
    {
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
