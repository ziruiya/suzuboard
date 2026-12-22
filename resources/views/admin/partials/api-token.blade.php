function readAdminToken() {
    // DB-02: the credential lives in the httpOnly suzu_auth_token cookie
    // and is bridged server-side (CookieAuthBridge); JS only reads the
    // suzu_auth_session presence fingerprint. A truthy return means
    // "session present" - it is never sent as an Authorization value.
    try {
      var m = document.cookie.match(/(?:^|;\s*)suzu_auth_session=([^;]*)/);
      var v = m ? decodeURIComponent(m[1]) : '';
      if (!v) return '';
      ['access_token', 'SUZU_ACCESS_TOKEN', 'auth_data', 'XBOARD_ACCESS_TOKEN'].forEach(function (k) {
        try { localStorage.removeItem(k); } catch (e) {}
      });
      return 'cookie:' + v;
    } catch (e) { /* cookie unavailable */ }
    return '';
  }
