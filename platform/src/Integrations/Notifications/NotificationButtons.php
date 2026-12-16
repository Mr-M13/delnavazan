<?php
namespace Delnavazan\Platform\Integrations\Notifications;

use Delnavazan\Platform\Core\Support\CommunicationDesignTokens as Tokens;

/** Parses authored CTA markup before any recipient values enter the template. */
final class NotificationButtons {
    public const ALIGNMENTS = array('right', 'center', 'left');
    private const MARKER = '/\[\/?button\b/i';
    private const BLOCK = '~\[button((?:[ \t]+[a-z]+="[^"\r\n]*")+)[ \t]*\]([^\[]*)\[/button\]~';
    private const STYLES = array(
        'primary' => array('action_primary', 'on_action'),
        'secondary' => array('action_secondary', 'on_action'),
        'whatsapp' => array('success', 'on_action'),
        'payment' => array('highlight', 'text_primary'),
        'success' => array('success_surface', 'success'),
        'danger' => array('error', 'on_action'),
        'neutral' => array('surface_muted', 'text_primary'),
    );

    public static function palette(): array {
        return array_map(static fn(array $colors): array => array_map(array(Tokens::class, 'color'), $colors), self::STYLES);
    }

    public static function hasButtons(string $body): bool {
        return preg_match(self::MARKER, $body) === 1;
    }

    public static function urlVariables(string $eventKey, string $channel): array {
        return array_values(array_filter(NotificationCatalogue::variables($eventKey),
            static fn(string $code): bool => str_ends_with($code, '_url')
                && ($channel === 'email' || !in_array($code, array('claim_url', 'join_url'), true))));
    }

    public static function render(string $eventKey, string $channel, string $body, callable $replace): array {
        $variables = $eventKey === '' ? array() : self::urlVariables($eventKey, $channel);
        $parts = self::resolve($body, $variables, $replace);
        return $parts === null
            ? array('body' => $replace($body))
            : array('body' => self::text($parts), 'button_parts' => $parts);
    }

    /**
     * @return list<string|array{label:string,url:string,style:string,align:?string}>|null
     * @throws NotificationTemplateValidationException for malformed or disallowed buttons
     */
    public static function parse(string $body, array $urlVariables): ?array {
        if (!self::hasButtons($body)) return null;

        $parts = array();
        $offset = 0;
        preg_match_all(self::BLOCK, $body, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($matches as $index => $match) {
            [$block, $start] = $match[0];
            $prose = substr($body, $offset, $start - $offset);
            self::requireNoMarker($prose);
            $parts[] = $prose;
            $offset = $start + strlen($block);
            $number = $index + 1;
            $attributes = array();
            preg_match_all('/([a-z]+)="([^"]*)"/', $match[1][0], $pairs, PREG_SET_ORDER);
            foreach ($pairs as [, $name, $value]) {
                if (!in_array($name, array('url', 'style', 'align'), true) || isset($attributes[$name])) {
                    self::reject("Button $number: use only url, style and align, once each.");
                }
                $attributes[$name] = $value;
            }
            $label = self::label($match[2][0]);
            if ($label === '' || strpbrk($label, '<>') !== false) self::reject("Button $number: enter a plain-text label.");
            $style = $attributes['style'] ?? 'primary';
            if (!isset(self::STYLES[$style])) self::reject("Button $number: select a supported style.");
            $align = $attributes['align'] ?? null;
            if ($align !== null && !in_array($align, self::ALIGNMENTS, true)) self::reject("Button $number: align must be right, center or left.");
            $url = $attributes['url'] ?? '';
            if (preg_match('/^\{\{([a-z][a-z0-9_]{0,63})\}\}$/D', $url, $variable)) {
                if (!in_array($variable[1], $urlVariables, true)) self::reject("Button $number: select an available URL placeholder for this channel.");
            } elseif (!self::validUrl($url)) {
                self::reject("Button $number: enter a complete HTTPS URL or select an available URL placeholder.");
            }
            $parts[] = array('label'=>$label, 'url'=>$url, 'style'=>$style, 'align'=>$align);
        }
        $tail = substr($body, $offset);
        self::requireNoMarker($tail);
        $parts[] = $tail;
        return $parts;
    }

    public static function resolve(string $body, array $urlVariables, callable $replace): ?array {
        $parts = self::parse($body, $urlVariables);
        if ($parts === null) return null;
        foreach ($parts as &$part) {
            if (is_string($part)) {
                $part = $replace($part);
                continue;
            }
            if (str_starts_with($part['url'], '{{')) $part['url'] = $replace($part['url']);
            $part['label'] = self::label(strip_tags($replace($part['label'])));
            if (!self::validUrl($part['url']) || $part['label'] === '') self::reject('A button destination or label is missing or invalid after resolving placeholders.');
        }
        return $parts;
    }

    public static function text(array $parts): string {
        $text = '';
        foreach ($parts as $part) {
            $text .= is_string($part) ? $part : "\n\n".$part['label']."\n".$part['url']."\n\n";
        }
        return DelnavazanEmailRenderer::text($text);
    }

    /** Only code-owned attributes and validated URLs become clickable. Also safe for persisted parts. */
    public static function html(array $button, string $channel, bool $rtl): string {
        $url = (string) ($button['url'] ?? '');
        $label = (string) ($button['label'] ?? '');
        if (!self::validUrl($url) || $label === '') return '';
        $style = is_string($button['style'] ?? null) ? $button['style'] : 'primary';
        $palette = self::palette();
        [$background, $foreground] = $palette[$style] ?? $palette['primary'];
        $align = $button['align'] ?? null;
        if (!in_array($align, self::ALIGNMENTS, true)) $align = $rtl ? 'right' : 'left';
        $colors = 'background-color:'.$background.';color:'.$foreground.';';
        $wrapping = 'max-width:100%;box-sizing:border-box;white-space:normal;overflow-wrap:anywhere;word-wrap:break-word;';
        $label = '<span dir="auto">'.self::escape($label).'</span>';
        $href = 'href="'.self::escape($url).'"';
        if ($channel === 'website') {
            return '<div style="text-align:'.$align.';margin-block:12px;"><a class="dzn-button" '.$href
                .' style="'.$colors.$wrapping.'min-height:44px;text-align:center;">'.$label.'</a></div>';
        }
        return '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="margin:0 0 14px;"><tr><td align="'.$align.'">'
            .'<table role="presentation" cellspacing="0" cellpadding="0" border="0" style="max-width:100%;"><tr><td align="center" bgcolor="'.$background.'" style="border-radius:8px;mso-padding-alt:11px 20px;">'
            .'<a '.$href.' style="display:inline-block;padding:11px 20px;line-height:22px;font-size:'.Tokens::TYPE['button'].';font-weight:bold;text-decoration:none;border-radius:8px;mso-padding-alt:0;'.$colors.$wrapping.'">'.$label
            .'</a></td></tr></table></td></tr></table>';
    }

    public static function portalHtml(array $parts, bool $rtl): string {
        $html = '';
        foreach ($parts as $part) {
            if (is_string($part) && trim($part) !== '') {
                $html .= '<p dir="auto">'.nl2br(self::escape(trim($part)), false).'</p>';
            } elseif (is_array($part)) {
                $html .= self::html($part, 'website', $rtl);
            }
        }
        return $html;
    }

    public static function validUrl(string $url): bool {
        if (strlen($url) > 2048 || !preg_match('~^https://~i', $url)
            || preg_match('~[\x00-\x20\x7f<>"{}\\\\]~', $url)
            || filter_var($url, FILTER_VALIDATE_URL) === false) return false;
        $parts = parse_url($url);
        return !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass']);
    }

    private static function label(string $label): string {
        return trim(preg_replace('/\s+/u', ' ', $label) ?? '');
    }

    private static function escape(string $value): string {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function requireNoMarker(string $text): void {
        if (self::hasButtons($text)) self::reject('Malformed button. Use Insert Button or use [button url="…" style="primary"]Label[/button]. Buttons cannot be nested.');
    }

    private static function reject(string $message): never {
        throw new NotificationTemplateValidationException(array($message));
    }
}
