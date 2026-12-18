<?php
namespace ParishRoster;
defined('ABSPATH') || exit;

function parish_logo($state) {
    if (empty($state['parish_logo']) || ($state['logo_site']??'')!==home_url()) return '';
    return wp_get_attachment_image_url($state['parish_logo'],'thumbnail')?:'';
}

function serviam_brand($state) {
    $logo=parish_logo($state);
    $icon=$logo?'<img src="'.esc_url($logo).'" alt="" width="48" height="48" style="object-fit:contain;border-radius:6px">':
        '<svg aria-hidden="true" width="40" height="48" viewBox="0 0 40 48" fill="none" stroke="#efcb85" stroke-width="2"><path d="M3 44V21Q3 9 20 3Q37 9 37 21V44Z"/><path d="M20 12V35M11 20H29" stroke-width="3"/><path d="M3 34Q14 34 20 41Q26 34 37 34"/></svg>';
    $name=empty($state['parish_name'])?'':'<small style="display:block;color:#f3d79f;font:600 14px/1.4 system-ui,sans-serif">'.esc_html($state['parish_name']).'</small>';
    return '<div style="display:flex;align-items:center;gap:12px;min-width:0;overflow-wrap:anywhere">'.$icon.'<div><strong style="color:white;font:normal 30px/1.1 Georgia,serif">Serviam</strong>'.$name.'</div></div>';
}

function brand_banner($state) {
    return '<div style="background:#203451;border-radius:10px;padding:16px 20px;margin-bottom:18px">'.serviam_brand($state).'</div>';
}

function save_branding(&$state) {
    $id=absint(field('parish_logo',false));
    require_valid(!$id || (wp_attachment_is_image($id) && wp_get_attachment_image_url($id,'thumbnail')),'Select an image from the Media Library.');
    $state['parish_logo']=$id;
    $state['logo_site']=home_url();
    $state['parish_name']=field('parish_name',false);
    return 'Parish branding saved.';
}

function branding_fields($state) {
    echo '<section><h2>Parish branding</h2><p>Personalize the tablet and minister portal. The parish name also appears on assignment reminders.</p>';
    echo brand_banner($state);
    form('branding');
    input('Parish name (optional)','parish_name',$state['parish_name']??'');
    hidden('parish_logo',parish_logo($state)?$state['parish_logo']:0);
    echo '<div class="line"><button type="button" class="button" id="serviam-logo">Choose parish logo</button><button type="button" class="button-link" id="serviam-reset-logo">Use Serviam emblem</button><span id="serviam-logo-status" role="status"></span></div><p>Choose a square image from the Media Library. Save to refresh the preview.</p>';
    finish('Save branding',true);
    echo '</section>';
}
