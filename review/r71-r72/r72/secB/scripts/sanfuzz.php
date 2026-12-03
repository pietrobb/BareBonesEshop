<?php
// usage: php sanfuzz.php TREE N SEED > out.json  -- random rich-text payloads + sanitizer output
chdir($argv[1]); require 'src/autoload.php';
mt_srand((int)($argv[3] ?? 1));
$atoms = ['<p>','</p>','<a href="x">','<a title="','">','</a>','<svg>','</svg>','<math>','</math>','<mtext>','<mglyph>','<style>','</style>','<noscript>','</noscript>','<noembed>','</noembed>','<xmp>','</xmp>','<iframe>','</iframe>','<textarea>','</textarea>','<title>','</title>','<template>','</template>','<table>','<tr>','<td>','</table>','<select>','<option>','<!--','-->','--!>','<!-->','<?','?>','<![CDATA[',']]>','<img src=x onerror=alert(1)>','<b>','</b>','<pre>','</pre>','<form>','<plaintext>','<listing>','<image src=x onerror=alert(2)>','"',"'",'>','<','&lt;','&gt;','&amp;','&#60;','&#x3c;','<br/>','</br>','<p/>','<object>','<desc>','<foreignObject>','<annotation-xml encoding="text/html">','<head>','<body>','<html>','<frameset>','<script>alert(3)</script>','<style><img src=x onerror=alert(4)></style>','<a href="javascript:alert(5)">','<keygen>','<frame>','<noframes>','<li>','<ul>','<h2>','<code>','<blockquote>','<isindex>','<basefont>','<bgsound>','<marquee>','<details open ontoggle=alert(6)>','<svg/onload=alert(7)>','<a title=x>','<a title="</noscript><img src=x onerror=alert(8)>">','<a href="</style><img src=x onerror=alert(9)>">','<p title="x">',"\0","\x0b","\xc2\xa0","\xef\xbf\xbe","\xed\xa0\x80"];
$out = [];
for ($i = 0; $i < (int)$argv[2]; $i++) {
  $n = mt_rand(2, 9); $s = '';
  for ($j = 0; $j < $n; $j++) $s .= $atoms[mt_rand(0, count($atoms) - 1)] . (mt_rand(0,3)===0 ? 'x' : '');
  $o = Security::sanitizeRichHtml($s);
  if (!mb_check_encoding($o, 'UTF-8')) $o = mb_convert_encoding($o, 'UTF-8', 'UTF-8');
  $out[] = [$s, $o];
}
echo json_encode($out, JSON_INVALID_UTF8_SUBSTITUTE);
