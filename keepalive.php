<?php

// Keep PHP sessions alive
// Receives requests via AJAX in the background every 8 mins to prevent PHP garbage collection ending sessions
//  See footer.php & js/keepalive.js

ini_set('session.use_strict_mode', '1');   // IT-RT2-AUTH-9: never adopt a session id the browser made up
session_start();
session_write_close();
