<?php
chdir(__DIR__ . '/../tree');
require 'src/autoload.php';
$_SERVER['REMOTE_ADDR'] = '127.0.0.9';
Bootstrap::initStoreContext('/', '127.0.0.1');
I18n::setLocale('en');
echo GuestCheckoutAccount::sendLink(Orders::byId(1), 'en'), "\n";
