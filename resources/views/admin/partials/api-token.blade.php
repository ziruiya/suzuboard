function readAdminToken() {
    var key = 'XBOARD_ACCESS_TOKEN';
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
