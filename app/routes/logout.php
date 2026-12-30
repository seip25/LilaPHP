<?php

use Core\Auth;
use Core\Request;

// GET /logout → closes the session and goes home.
Request::GET(function () {
    // Links on other sites cannot sign your users out.
    if (($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
        redirect('/');
    }
    Auth::logout();
    redirect('/', 'Sesión cerrada.', 'info');
});
