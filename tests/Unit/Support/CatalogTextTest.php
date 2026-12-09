<?php

use App\Support\CatalogText;

it('turns the export\'s literal backslash-n sequences into paragraph breaks', function () {
    expect(CatalogText::cleanDescription('Great grip.\n\nQuiet ride.\nLong life.'))
        ->toBe("Great grip.\n\nQuiet ride.\n\nLong life.");
    expect(CatalogText::cleanDescription('One.\r\nTwo.'))->toBe("One.\n\nTwo.");
});

it('strips HTML, decodes entities and collapses whitespace', function () {
    expect(CatalogText::cleanDescription('<p>Tough &amp; quiet</p><p>  Wet   grip&nbsp;tested </p>'))
        ->toBe("Tough & quiet\n\nWet grip tested");
    expect(CatalogText::cleanDescription('Line one<br/>Line two<BR>Line three'))
        ->toBe("Line one\n\nLine two\n\nLine three");
});

it('is idempotent', function () {
    $once = CatalogText::cleanDescription('A.\nB.<br>C.');

    expect(CatalogText::cleanDescription($once))->toBe($once);
});

it('returns null when nothing readable is left', function () {
    expect(CatalogText::cleanDescription(null))->toBeNull();
    expect(CatalogText::cleanDescription(''))->toBeNull();
    expect(CatalogText::cleanDescription('  \n  <br> <p></p> '))->toBeNull();
});
