<?php
declare(strict_types=1);

namespace App\Storefront;

use App\Core\Logger;

/**
 * The small template engine the storefront views are written in. No dependency, no build step.
 *
 *   {{ name }}                    escaped output (the default)
 *   {{{ name }}}                  raw output — only for HTML built by Html/Shop, never for data
 *   {{ name.deep.path }}          a value inside arrays
 *   {{#each items}} … {{/each}}   repeats; inside, the item's own keys, {{ this }} and {{ . }} work
 *   {{@index}} {{@number}} {{@first}} {{@last}}   inside an each block
 *   {{#if value}} … {{else}} … {{/if}}
 *   {{#unless value}} … {{/unless}}
 *   {{> partial }}                another file from the same views folder
 *
 * A missing value prints nothing. A value is never interpreted again: "<script>" or "{{" inside a
 * value is printed as text (the test proves it).
 */
final class View
{
    /** @var array<string,string> template file => compiled PHP */
    private static array $compiled = [];

    /** Compile-time depth of the {{#each}} blocks inside the template being compiled. */
    private int $depth = 0;

    public function __construct(private string $dir)
    {
    }

    public static function make(): self
    {
        return new self(APP_PATH . '/storefront/views');
    }

    /** @param array<string,mixed> $data */
    public function render(string $template, array $data = []): string
    {
        $file = $this->dir . '/' . $template . '.tpl';
        if (!is_file($file)) {
            Logger::error('Storefront view is missing: ' . $template);
            return '';
        }
        $php = self::$compiled[$file] ??= $this->compile((string) file_get_contents($file), $template);
        if ($php === '') {
            return '';
        }
        $scope = $data;
        $view = $this;
        ob_start();
        try {
            eval('?>' . $php);
        } catch (\Throwable $e) {
            ob_end_clean();
            Logger::error('Storefront view "' . $template . '" failed: ' . get_class($e) . ': ' . $e->getMessage());
            return '';
        }
        return (string) ob_get_clean();
    }

    /** Compile a template into PHP. Returns '' when the template is malformed. */
    public function compile(string $source, string $name = 'inline'): string
    {
        $this->depth = 0;
        $parts = preg_split('/(\{\{\{.*?\}\}\}|\{\{.*?\}\})/s', $source, -1, PREG_SPLIT_DELIM_CAPTURE);
        if (!is_array($parts)) {
            return '';
        }
        $out = '';
        $stack = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            if (str_starts_with($part, '{{{') && str_ends_with($part, '}}}')) {
                $out .= '<?php echo (string) (' . $this->valueExpr(trim(substr($part, 3, -3))) . '); ?>';
                continue;
            }
            if (!str_starts_with($part, '{{') || !str_ends_with($part, '}}')) {
                $out .= $part;
                continue;
            }
            $tag = trim(substr($part, 2, -2));
            if (str_starts_with($tag, '#each ')) {
                $this->depth++;
                $d = $this->depth;
                $out .= '<?php $__it' . $d . ' = ' . $this->valueExpr(trim(substr($tag, 6))) . ';'
                    . ' $__i' . $d . ' = 0; $__n' . $d . ' = is_array($__it' . $d . ') ? count($__it' . $d . ') : 0;'
                    . ' foreach (is_array($__it' . $d . ') ? $__it' . $d . ' : [] as $__item' . $d . '): $__i' . $d . '++; ?>';
                $stack[] = ['each', $d];
                continue;
            }
            if (str_starts_with($tag, '#if ')) {
                $out .= '<?php if (' . $this->truthyExpr(trim(substr($tag, 4))) . '): ?>';
                $stack[] = ['if', 0];
                continue;
            }
            if (str_starts_with($tag, '#unless ')) {
                $out .= '<?php if (!(' . $this->truthyExpr(trim(substr($tag, 8))) . ')): ?>';
                $stack[] = ['unless', 0];
                continue;
            }
            if ($tag === 'else' || $tag === 'else:' || str_starts_with($tag, 'else ')) {
                $out .= '<?php else: ?>';
                continue;
            }
            if ($tag === '/each') {
                $top = array_pop($stack);
                if (($top[0] ?? '') !== 'each') {
                    return $this->fail($name, '{{/each}} without an opening {{#each}}');
                }
                $d = (int) $top[1];
                $out .= '<?php endforeach; unset($__it' . $d . ', $__item' . $d . ', $__i' . $d . ', $__n' . $d . '); ?>';
                $this->depth--;
                continue;
            }
            if ($tag === '/if' || $tag === '/unless') {
                $top = array_pop($stack);
                if (!in_array($top[0] ?? '', ['if', 'unless'], true)) {
                    return $this->fail($name, '{{' . $tag . '}} without an opening block');
                }
                $out .= '<?php endif; ?>';
                continue;
            }
            if (str_starts_with($tag, '>')) {
                $partial = trim(substr($tag, 1));
                $out .= '<?php echo $view->render(' . var_export($partial, true) . ', $scope); ?>';
                continue;
            }
            if (str_starts_with($tag, '!')) {
                continue;
            }
            $out .= '<?php echo htmlspecialchars((string) (is_scalar(' . $this->valueExpr($tag) . ') ? ' . $this->valueExpr($tag) . ' : \'\'), ENT_QUOTES | ENT_SUBSTITUTE, \'UTF-8\'); ?>';
        }
        if ($stack !== []) {
            return $this->fail($name, 'an unclosed block');
        }
        return $out;
    }

    private function fail(string $name, string $problem): string
    {
        Logger::error('Storefront view "' . $name . '" did not compile: ' . $problem);
        return '';
    }

    /**
     * A path as a PHP expression. Inside an each block the current item is read first and the page
     * data is the fallback, so `{{#each products}}{{name}}{{/each}}` works without a prefix.
     */
    private function valueExpr(string $path): string
    {
        $path = trim($path);
        if ($path === 'this' || $path === '.') {
            return $this->depth > 0 ? '$__item' . $this->depth . ' ?? null' : '$scope';
        }
        if ($path === '@index') {
            return $this->depth > 0 ? '$__i' . $this->depth . ' - 1' : '0';
        }
        if ($path === '@number') {
            return $this->depth > 0 ? '$__i' . $this->depth : '0';
        }
        if ($path === '@first') {
            return $this->depth > 0 ? '$__i' . $this->depth . ' === 1' : 'false';
        }
        if ($path === '@last') {
            return $this->depth > 0 ? '$__i' . $this->depth . ' === $__n' . $this->depth : 'false';
        }
        $segments = array_values(array_filter(explode('.', $path), static fn (string $s): bool => $s !== ''));
        if ($segments === []) {
            return 'null';
        }
        $first = array_shift($segments);
        if ($this->depth > 0) {
            $expr = '(is_array($__item' . $this->depth . ' ?? null) ? ($__item' . $this->depth . '[' . var_export($first, true) . '] ?? null) : null)';
            $expr .= ' ?? ($scope[' . var_export($first, true) . '] ?? null)';
        } else {
            $expr = '($scope[' . var_export($first, true) . '] ?? null)';
        }
        foreach ($segments as $segment) {
            $expr = '(is_array(' . $expr . ') ? (' . $expr . '[' . var_export($segment, true) . '] ?? null) : null)';
        }
        return $expr;
    }

    private function truthyExpr(string $path): string
    {
        // Wrap the value once: an @first / @last expression is not a plain variable and must not be
        // pasted into another expression without parentheses.
        $expr = '(' . $this->valueExpr($path) . ')';
        return '(is_array(' . $expr . ') ? ' . $expr . ' !== []'
            . ' : (is_string(' . $expr . ') ? trim(' . $expr . ') !== \'\''
            . ' : (is_object(' . $expr . ') ? true : (' . $expr . ' == true && ' . $expr . ' !== 0 && ' . $expr . ' !== \'0\' && ' . $expr . ' !== \'\'))))';
    }
}
