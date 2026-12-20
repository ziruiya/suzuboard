function readAdminToken() {
    // (a) The SPA's storage helper writes the login token under
    // 'XBOARD_ACCESS_TOKEN': the helper prefixes the item name
    // 'access_token' with 'Xboard_' and upper-cases the whole key in
    // getKey(). The envelope is {"value":"Bearer ...","time":<ms>,
    // "expire":<ms>} with expire an absolute millisecond timestamp. That
    // key belongs to the SPA: never remove it here; if it is missing,
    // malformed or expired, fall through to the next source.
    var spaStored = localStorage.getItem('XBOARD_ACCESS_TOKEN');
    if (spaStored !== null) {
      try {
        var spaEntry = JSON.parse(spaStored);
        if (spaEntry && spaEntry.value && (spaEntry.expire == null || spaEntry.expire > Date.now())) {
          return spaEntry.value;
        }
      } catch (e) {
        // Not a JSON envelope; fall through to the next source.
      }
    }
    // (b) Bare 'access_token' envelope, kept as a fallback source; the
    // current SPA bundle does not write this key.
    var bareStored = localStorage.getItem('access_token');
    if (bareStored !== null) {
      try {
        var bareEntry = JSON.parse(bareStored);
        if (bareEntry && bareEntry.value && (bareEntry.expire == null || bareEntry.expire > Date.now())) {
          return bareEntry.value;
        }
      } catch (e) {
        // Not a JSON envelope; fall through to the legacy sources.
      }
    }
    var key = 'SUZU_ACCESS_TOKEN';
    var stored = localStorage.getItem(key);
    if (stored === null) return localStorage.getItem('auth_data') || '';
    try {
      var entry = JSON.parse(stored);
      if (entry.expire == null || entry.expire > Date.now()) {
        return entry.value || localStorage.getItem('auth_data') || '';
      }
    } catch (e) {
      // Match the SPA's handling of invalid storage.
    }
    localStorage.removeItem(key);
    localStorage.removeItem('auth_data');
    return '';
  }
