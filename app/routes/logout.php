<?php

use Core\Auth;
use Core\Request;

// GET /logout → closes the session and goes home.
Request::GET(function () {
    Auth::logout();
    redirect('/', 'Sesión cerrada.', 'info');
});
