<?php
declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later
header('Cache-Control: private, no-store');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
if (($_SERVER['HTTPS'] ?? '') === '' || $_SERVER['HTTPS'] === 'off') {
    http_response_code(403);
    exit('HTTPS required');
}
?><!doctype html>
<html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Connect BeamPoddy</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#101719;color:#ecf0ea;font:16px/1.6 system-ui,sans-serif}
main{width:min(520px,calc(100% - 32px));margin:12vh auto;border-top:4px solid #aff6c7;padding:32px;background:#1a2225}
h1{font-size:clamp(2rem,7vw,3rem);line-height:1.04;letter-spacing:-.05em}
p,small{color:#b4c3bf}a{display:inline-block;background:#aff6c7;color:#152523;padding:13px 20px;text-decoration:none;font-weight:750;border-radius:6px}
</style><main><small>BEAMPODDY / DEVICE PAIRING</small><h1>Connect your player</h1>
<p>Open this link on the Android phone running BeamPoddy. The setup code can be used once and expires in five minutes.</p>
<a id="go" hidden href="#">Open app</a><p id="status">Reading setup link…</p></main>
<script>
(() => {
  const match = /^#code=([A-Za-z0-9_-]{43})&type=hub$/.exec(location.hash);
  const setupUrl = location.href;
  const link = document.getElementById('go');
  document.getElementById('status').textContent = match
    ? 'Confirm the connection in the app.' : 'Invalid or missing setup code.';
  if (match) { link.href = 'beampoddy://setup?url=' + encodeURIComponent(setupUrl); link.hidden = false; }
  history.replaceState(null, '', location.pathname);
})();
</script></html>
