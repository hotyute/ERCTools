<?php
// Shared text colours; callers supply a unique id and an accessible label.
$paletteId = $colourPaletteControl['id'];
$paletteLabel = $colourPaletteControl['label'] ?? 'Text colour';
$paletteColours = [
    'Black' => '#000000', 'Grey' => '#808080', 'White' => '#FFFFFF', 'Red' => '#FF0000',
    'Orange' => '#FFA500', 'Yellow' => '#FFFF00', 'Lime' => '#00FF00', 'Green' => '#008000',
    'Cyan' => '#00FFFF', 'Blue' => '#0000FF', 'Purple' => '#800080', 'Magenta' => '#FF00FF',
];
?>
<div class="colour-palette-control" data-colour-palette>
    <button type="button" class="colour-palette-trigger" data-colour-palette-trigger aria-label="<?= e($paletteLabel) ?>"
            title="<?= e($paletteLabel) ?>" aria-haspopup="dialog" aria-expanded="false" aria-controls="<?= e($paletteId) ?>">
        <span aria-hidden="true">A</span>
    </button>
    <div class="colour-palette-panel" id="<?= e($paletteId) ?>" data-colour-palette-panel popover="auto" role="dialog"
         aria-label="<?= e($paletteLabel) ?> palette" data-recovery-ignore>
        <div class="colour-palette-swatches" role="group" aria-label="Standard text colours">
            <?php foreach ($paletteColours as $name => $hex): ?>
                <?php
                $rgb = sscanf($hex, '#%2x%2x%2x');
                $swatchInk = $rgb[0] * 299 + $rgb[1] * 587 + $rgb[2] * 114 >= 150000 ? '#14263B' : '#FFFFFF';
                ?>
                <button type="button" class="colour-palette-swatch" data-colour-palette-value="<?= e($hex) ?>" style="--swatch-colour:<?= e($hex) ?>;--swatch-ink:<?= e($swatchInk) ?>"
                        aria-label="<?= e($name) ?>" title="<?= e($name) ?>" aria-pressed="false"></button>
            <?php endforeach; ?>
        </div>
        <button type="button" class="colour-palette-custom" data-colour-palette-custom>Custom colour…</button>
        <input type="color" class="colour-palette-native" data-colour-palette-input value="#586b7d" aria-label="Custom text colour" tabindex="-1">
    </div>
</div>
