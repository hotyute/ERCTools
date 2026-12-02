<?php
declare(strict_types=1);
namespace ERCHub;

use InvalidArgumentException;

/** Small, allowlisted text styles: content stays plain text, never stored HTML/CSS. */
final class TextFormatting
{
    public static function normalise(mixed $input, bool $bold = false): array
    {
        if (!is_array($input) || ($input !== [] && array_is_list($input))) throw new InvalidArgumentException('Choose valid text formatting.');
        $defaults = ['text_color'=>'','font_size_px'=>null,'is_bold'=>$bold,'is_italic'=>false,'is_underline'=>false,'text_align'=>'left'];
        if (array_diff(array_keys($input), array_keys($defaults))) throw new InvalidArgumentException('Choose valid text formatting controls.');
        $values = array_replace($defaults, $input);
        if (!is_string($values['text_color']) || ($values['text_color'] !== '' && !preg_match('/^#[0-9a-f]{6}$/iD', $values['text_color']))) {
            throw new InvalidArgumentException('Choose a valid text colour.');
        }
        $values['text_color'] = strtoupper($values['text_color']);
        $size = $values['font_size_px'];
        if ($size === '' || $size === null) $values['font_size_px'] = null;
        else {
            $size = is_int($size) || is_string($size) ? filter_var($size, FILTER_VALIDATE_INT) : false;
            if ($size === false || $size < 8 || $size > 32) throw new InvalidArgumentException('Text size must be a whole number from 8 to 32 px.');
            $values['font_size_px'] = $size;
        }
        foreach (['is_bold','is_italic','is_underline'] as $key) {
            if (!in_array($values[$key], [true,false,0,1,'0','1'], true)) throw new InvalidArgumentException('Choose valid text style switches.');
            $values[$key] = in_array($values[$key], [true,1,'1'], true);
        }
        if (!in_array($values['text_align'], ['left','center','right'], true)) throw new InvalidArgumentException('Choose Left, Centre or Right alignment.');
        return $values;
    }

    public static function eventStyles(mixed $input): array
    {
        if (!is_array($input) || array_diff(array_keys($input), ['title','description'])) throw new InvalidArgumentException('Choose valid event text formatting.');
        return ['title'=>self::normalise($input['title'] ?? [], true), 'description'=>self::normalise($input['description'] ?? [])];
    }
}
