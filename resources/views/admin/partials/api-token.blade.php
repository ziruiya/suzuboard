function readAdminToken() {
    // (a) 'access_token' is written by the SPA on login as a JSON envelope
    // {"value":"Bearer ...","time":<ms>,"expire":<ms>}. That key belongs to
    // the SPA: never remove it here; if it is missing, malformed or expired,
    // fall through to the next source.
    var spaStored = localStorage.getItem('access_token');
    if (spaStored !== null) {
      try {
        var spaEntry = JSON.parse(spaStored);
        if (spaEntry && spaEntry.value && (spaEntry.expire == null || spaEntry.expire > Date.now())) {
          return spaEntry.value;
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
