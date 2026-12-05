<?php
// php smtpmock.php <port> <dir>: local SMTP mock. Mode read per connection from <dir>/mode:
//   ok        accept every message (saved to <dir>/mail-N.eml)
//   refuse    421 at connect (a refused/down server)
//   dataclose accept and SAVE the message, then close the connection instead of answering 250 after DATA
//             (delivered, but the client sees a failure: "timeout after DATA")
[, $port, $dir] = $argv;
@mkdir($dir, 0700, true);
$srv = stream_socket_server("tcp://127.0.0.1:$port", $errno, $errstr);
if (!$srv) die("listen: $errstr\n");
$n = count(glob("$dir/mail-*.eml") ?: []);
while ($c = @stream_socket_accept($srv, -1)) {
    $mode = trim((string)@file_get_contents("$dir/mode")) ?: 'ok';
    if ($mode === 'refuse') { fwrite($c, "421 4.3.2 Service not available\r\n"); fclose($c); continue; }
    fwrite($c, "220 mock ESMTP\r\n");
    $data = false; $msg = ''; $rcpt = [];
    stream_set_timeout($c, 15);
    while (($line = fgets($c)) !== false) {
        if ($data) {
            if (rtrim($line, "\r\n") === '.') {
                $data = false; $n++;
                file_put_contents("$dir/mail-$n.eml", 'X-Rcpt: ' . implode(',', $rcpt) . "\r\n" . $msg);
                if ($mode === 'dataclose') { fclose($c); continue 2; }
                fwrite($c, "250 2.0.0 queued as $n\r\n"); $msg = ''; $rcpt = [];
                continue;
            }
            $msg .= $line; continue;
        }
        $cmd = strtoupper(substr(trim($line), 0, 4));
        if ($cmd === 'EHLO' || $cmd === 'HELO') fwrite($c, "250-mock\r\n250 8BITMIME\r\n");
        elseif ($cmd === 'MAIL') fwrite($c, "250 OK\r\n");
        elseif ($cmd === 'RCPT') { $rcpt[] = trim(substr(trim($line), 8)); fwrite($c, "250 OK\r\n"); }
        elseif ($cmd === 'DATA') { $data = true; fwrite($c, "354 go\r\n"); }
        elseif ($cmd === 'QUIT') { fwrite($c, "221 bye\r\n"); break; }
        else fwrite($c, "250 OK\r\n");
    }
    @fclose($c);
}
