<?php
// A fixed-size, selection-based editor. The shared JS keeps the plain form value in sync.
$richId = $richTextControl['id'];
$richLabel = $richTextControl['label'];
?>
<div class="rich-text-field" data-rich-text-field>
    <span id="<?= e($richId) ?>-label"><?= e($richLabel) ?></span>
    <div class="rich-text-editor" data-rich-text-editor>
        <div class="rich-text-toolbar" role="toolbar" aria-label="<?= e($richLabel) ?> Formatting">
            <?php foreach (['bold' => ['Bold', '<b>B</b>'], 'italic' => ['Italic', '<i>I</i>'], 'underline' => ['Underline', '<u>U</u>']] as $command => [$label, $symbol]): ?>
                <button type="button" data-rich-command="<?= e($command) ?>" aria-label="<?= e($label) ?>" title="<?= e($label) ?>" aria-pressed="false"><?= $symbol ?></button>
            <?php endforeach; ?>
            <?php
            $colourPaletteControl = ['id' => $richId . '-colours', 'label' => 'Text colour'];
            require __DIR__ . '/_colour-palette.php';
            ?>
            <select class="rich-text-align" data-rich-align aria-label="Alignment" title="Paragraph alignment">
                <option value="left">Left</option><option value="center">Centre</option><option value="right">Right</option>
            </select>
            <button type="button" data-rich-clear aria-label="Clear formatting" title="Clear selected text formatting"><span aria-hidden="true">Tx</span></button>
        </div>
        <div class="rich-text-surface" id="<?= e($richId) ?>" data-rich-text-surface contenteditable="true" role="textbox" aria-multiline="true"
             aria-labelledby="<?= e($richId) ?>-label" aria-describedby="<?= e($richId) ?>-help" spellcheck="true"></div>
    </div>
    <textarea name="<?= e($richTextControl['name']) ?>" maxlength="<?= e($richTextControl['maxlength']) ?>" data-rich-text-source hidden></textarea>
    <span id="<?= e($richId) ?>-help" class="sr-only">Select words to format them. Alignment applies to the selected paragraphs.</span>
    <p class="rich-text-error" role="alert" data-rich-text-error hidden></p>
</div>
