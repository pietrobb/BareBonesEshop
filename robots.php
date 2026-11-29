<?php
/**
 * BareBones Shop — robots.txt endpoint.
 * Reachable at /robots.txt via the .htaccess rewrite. Dynamic so the Sitemap
 * directive carries the absolute configured app_url (never the request Host).
 */
require_once __DIR__ . '/src/autoload.php';

header('Content-Type: text/plain; charset=utf-8');

// R64: a staging copy (cli/staging-clone.php) is crawled by nobody.
echo StagingGuard::active() ? "User-agent: *\nDisallow: /\n" : Robots::txt(Security::currentStoreAppUrl());
