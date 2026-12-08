<?php
function ui_icon(string $name, int $size = 20): string {
    $name = preg_replace('/[^a-z-]/', '', $name);
    return '<svg class="ui-icon" width="'.$size.'" height="'.$size.'" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><use href="/sistema/assets/icons.svg#'.$name.'"></use></svg>';
}
function ui_brand(): string {
    return '<span class="brand-mark" aria-hidden="true"><i></i><i></i><i></i><i></i></span>';
}
