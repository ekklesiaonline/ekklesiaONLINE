<?php

namespace App\Controllers\Auth;

use App\Controllers\BaseController;
use CodeIgniter\HTTP\ResponseInterface;

class CsrfTokenController extends BaseController
{
    public function index(): ResponseInterface
    {
        $this->response->noCache();

        return $this->jsonResponse([
            'success'   => true,
            'message'   => 'OK',
            'token_name' => csrf_token(),
            'token'      => csrf_hash(),
            'header'    => csrf_header(),
        ]);
    }
}
