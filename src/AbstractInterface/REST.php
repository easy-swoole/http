<?php

namespace EasySwoole\Http\AbstractInterface;

use EasySwoole\Http\Request;
use EasySwoole\Http\Response;

abstract class REST extends Controller
{
    public function __construct(Request $request, Response $response, ?string $actionName)
    {
        if ($actionName !== null && $actionName !== '') {
            $actionName = $request->getMethod() . ucfirst($actionName);
        }
        parent::__construct($request, $response, $actionName);
    }
}
