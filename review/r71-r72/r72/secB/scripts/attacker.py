# minimal "attacker" listener: logs every request line to the file given in argv[2]
import http.server, sys
class H(http.server.BaseHTTPRequestHandler):
    def do_GET(self):
        open(sys.argv[2], 'a').write(self.path + '\n'); self.send_response(200); self.send_header('Content-Type','image/gif'); self.end_headers(); self.wfile.write(b'GIF89a')
    def log_message(self, *a): pass
http.server.HTTPServer(('127.0.0.1', int(sys.argv[1])), H).serve_forever()
