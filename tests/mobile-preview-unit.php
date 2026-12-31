<?php
namespace ParishRoster;
if (PHP_SAPI!=='cli' || defined('ABSPATH')) exit;
define('ABSPATH',__DIR__);
require_once dirname(__DIR__).'/mobile-push.php';
foreach ([false,true] as $urgent) {
    $private=push_preview(['privatePreview'=>true],'Sensitive title','Sensitive message',$urgent);
    if (str_contains(json_encode($private),'Sensitive') || str_contains($private['title'],'Emergency')!==$urgent) exit(1);
    if (push_preview([],'Title','Body',$urgent)!==['title'=>'Title','body'=>'Body']) exit(1);
}
echo "Private and standard alert previews passed.\n";
