<?php
/**
 * Berlioz Dev — capteur d'erreurs JavaScript côté navigateur (pages
 * publiques, hook wp_footer). Reprise de BerliozBrowserBeacon.
 *
 *  - Authentification : le navigateur ne peut pas porter la clé API. Le
 *    jeton de site est le SHA256 de la clé (non réversible, refusé par
 *    /ingest qui exige la vraie clé ; accepté par /ingest-browser avec
 *    limitation de débit).
 *  - Bruit : « Script error. » cross-origin et scripts d'autres domaines
 *    ignorés ; dédoublonnage et plafond d'envois par page.
 *  - Robustesse : tout est encapsulé, envoi par sendBeacon (ou fetch
 *    keepalive), jamais bloquant.
 */
if (!defined('ABSPATH')) {
    exit;
}

class Berlioz_Browser_Beacon
{
    const MAX_PER_PAGE = 10;

    /** Hook wp_footer. */
    public static function render()
    {
        try {
            if (is_admin() || is_feed() || (defined('REST_REQUEST') && REST_REQUEST) || wp_doing_ajax()) {
                return;
            }
            $token = Berlioz_Settings::browser_token();
            if ($token === '') {
                return;
            }
            echo self::script($token, Berlioz_Settings::platform_url() . '/api/v1/ingest-browser'); // phpcs:ignore WordPress.Security.EscapeOutput -- JSON encodé avec JSON_HEX_*
        } catch (Throwable $e) {
            // Jamais casser la page.
        }
    }

    /** Script inline, ou '' si le capteur ne doit pas s'activer. */
    public static function script($token, $ingestUrl)
    {
        if ($token === '' || $ingestUrl === '') {
            return '';
        }
        $cfg = json_encode(array(
            'url' => $ingestUrl,
            'token' => $token,
            'max' => self::MAX_PER_PAGE,
        ), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        $js = <<<JS
(function(){
  try {
    var C = $cfg;
    var origin = window.location.origin;
    var sent = 0, seen = {};
    function post(evt){
      try {
        if (sent >= C.max) return;
        var key = evt.type + '|' + evt.message + '|' + evt.source + '|' + evt.lineno;
        if (seen[key]) return;
        seen[key] = 1; sent++;
        evt.page_url = window.location.href;
        evt.timestamp = new Date().toISOString();
        var body = JSON.stringify(evt);
        if (navigator.sendBeacon) {
          var blob = new Blob([body], {type: 'application/json'});
          navigator.sendBeacon(C.url + '?t=' + C.token, blob);
        } else if (window.fetch) {
          fetch(C.url, {method:'POST', keepalive:true,
            headers:{'Content-Type':'application/json','X-Site-Token':C.token},
            body: body}).catch(function(){});
        }
      } catch(e){}
    }
    function sameOrigin(src){
      if (!src) return false;
      if (src.indexOf('http') !== 0) return true;
      return src.indexOf(origin) === 0;
    }
    window.addEventListener('error', function(e){
      try {
        if (e.target && (e.target.src || e.target.href)) {
          var res = e.target.src || e.target.href;
          if (!sameOrigin(res)) return;
          post({type:'resource_error', message:'Échec de chargement: ' + res,
                source: res, lineno: 0});
          return;
        }
        if (!e.message || e.message === 'Script error.') return;
        if (!sameOrigin(e.filename)) return;
        post({type:'js_error', message: String(e.message),
              source: e.filename || '', lineno: e.lineno || 0});
      } catch(x){}
    }, true);
    window.addEventListener('unhandledrejection', function(e){
      try {
        var r = e.reason;
        var msg = (r && (r.message || r.toString)) ? (r.message || String(r)) : 'Promesse rejetée';
        var src = (r && r.stack) ? String(r.stack).split('\\n')[0] : '';
        post({type:'unhandled_rejection', message: String(msg).slice(0,2000),
              source: src, lineno: 0});
      } catch(x){}
    });
  } catch(e){}
})();
JS;

        return "<script id=\"berlioz-dev-beacon\">\n" . $js . "\n</script>\n";
    }
}
