<?php

use Illuminate\Support\Facades\Blade;

/**
 * O build CSP do Livewire/Alpine aceita uma expressão por atributo: sem ponto e vírgula, `if`, arrow function,
 * método, template string, `?.`, `??` nem globais; e proíbe x-html. A lógica vai para resources/js/devaction-ui.js.
 */
const CSP_REFUSED = '/=>|;\s*\S|\?\.|\?\?|`|\.\.\.|\b(?:if|const|let|return|function|new)\b|\w\([^()]*\)\s*\{|(?<![\w$.\'])(?:document|window|navigator|localStorage|location|Math|String|Number|Boolean|Array|Object|Date|Intl|JSON|parseInt|parseFloat|setTimeout)\b/';

/** Ainda fora do padrão. A lista só diminui: componente novo já nasce compatível. */
const CSP_PENDING = [
    'avatar/group', 'chat/bubble', 'checklist/index', 'code-block', 'color-picker', 'combobox/option/create', 'context-menu',
    'date-picker/index', 'diff/composer', 'editor', 'file-tree', 'menu/checkbox', 'menu/item', 'menu/radio/index', 'otp-input',
    'pdf-viewer/index', 'pillbox/index', 'pillbox/input', 'reactions', 'resizable/handle', 'sidebar/toggle', 'slider',
];

/** @return list<string> */
function cspRefusedExpressions(string $source): array
{
    $source = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
    preg_match_all('/\s(x-(?:data|init|on|show|bind|text|model|effect|if|ui-)[\w:.-]*)="([^"]*)"/', $source, $matches, PREG_SET_ORDER);
    $refused = str_contains($source, 'x-html=') ? ['x-html'] : [];

    foreach ($matches as [, $name, $expression]) {
        $expression = (string) preg_replace('/@js(\((?:[^()]|(?1))*\))|\{\{.*?\}\}/s', '0', $expression);

        if (preg_match(CSP_REFUSED, (string) preg_replace("/'[^']*'/", "''", $expression))) {
            $refused[] = "{$name}={$expression}";
        }
    }

    return $refused;
}

/** @return array<string, array{0: string}> */
function cspComponents(): array
{
    $root = dirname(__DIR__, 2).'/resources/views/components/';
    $files = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $name = substr($file->getPathname(), strlen($root), -strlen('.blade.php'));
        $files[$name] = [$file->getPathname()];
    }

    ksort($files);

    return $files;
}

test('component expressions run on the CSP build', function (string $file) {
    expect(cspRefusedExpressions((string) file_get_contents($file)))->toBe([]);
})->with(fn () => array_diff_key(cspComponents(), array_flip(CSP_PENDING)));

test('the pending list only holds components that still need work', function (string $name) {
    expect(cspRefusedExpressions((string) file_get_contents(cspComponents()[$name][0])))->not->toBe([]);
})->with(CSP_PENDING);

test('state reaches the components as literals, without JSON.parse', function (string $template) {
    expect(Blade::render($template))->not->toContain('JSON.parse')
        ->and(cspRefusedExpressions(html_entity_decode(Blade::render($template))))->toBe([]);
})->with([
    'toast' => '<x-ui::toast.group :toasts="[[\'text\' => \'Saved\']]" />',
    'filter menu' => '<x-ui::filter-menu :value="[\'status\' => [\'open\']]" />',
    'cookie consent' => '<x-ui::cookie-consent />',
    'date range' => '<x-ui::date-range />',
    'timer' => '<x-ui::timer :seconds="90" />',
    'multiple combobox' => '<x-ui::combobox multiple :value="[\'a\', \'b\']" />',
    'danger dialog' => '<x-ui::danger-dialog name="drop" resource="shop" />',
]);

test('no skill example outside the pending list renders JSON.parse', function (string $file) {
    expect(Blade::render((string) file_get_contents($file)))->not->toContain('JSON.parse');
})->with(function () {
    $pending = array_map(fn (string $name): string => explode('/', $name)[0], CSP_PENDING);
    foreach (glob(dirname(__DIR__, 2).'/skill/examples/components/*.blade.php') ?: [] as $file) {
        if (! preg_match('/<x-ui::(?:'.implode('|', $pending).')\b/', (string) file_get_contents($file))) {
            yield basename($file, '.blade.php') => [$file];
        }
    }
});

test('the banner action keeps the handlers of the page', function () {
    expect(Blade::render('<x-ui::banner dismissible action="Ok" x-on:click="dismiss()" />'))
        ->toContain('x-on:click="dismissBanner()"')
        ->toContain('x-on:click="dismiss()"');
});

test('the expandable row compiles its key into every expression', function () {
    $html = Blade::render('<x-ui::table expandable><x-ui::table.rows><x-ui::table.row key="r1"><x-ui::table.cell>1</x-ui::table.cell><x-slot:detail>2</x-slot:detail></x-ui::table.row></x-ui::table.rows></x-ui::table>');

    expect($html)->not->toContain('@js(')->toContain("expanded['r1'] && 'rotate-90'");
});

test('array state survives quotes and markup', function () {
    $html = Blade::render('<x-ui::filter-menu :value="$value" />', ['value' => ['tag' => ['"><script>', "d'água"]]]);
    preg_match('/x-data="uiFilterMenu\(\{ value: (.*?) \}\)"/', $html, $matches);

    expect(json_decode(html_entity_decode($matches[1] ?? ''), true))->toBe(['tag' => ['"><script>', "d'água"]]);
});
