<?php

namespace App\Http\Controllers;

use App\Support\DeploymentStatus;
use Illuminate\Http\Request;
use Throwable;

final class DeploymentStatusController extends Controller
{
    public function show(Request $request)
    {
        $headers=['Cache-Control'=>'no-store, private, max-age=0','Pragma'=>'no-cache',
            'X-Content-Type-Options'=>'nosniff'];
        $root=config('deployment-status.private_root');
        $token=$request->bearerToken();
        if (!$request->isSecure() || $request->getQueryString()!==null || !is_string($root)
            || $root==='' || !is_string($token)) return response()->json(['error'=>'not_found'],404,$headers);
        try {
            $status=DeploymentStatus::read($root,base_path(),$token);
        } catch (Throwable $ignored) {
            // No paths, tokens, metadata or exception details in response/log.
            return response()->json(['error'=>'unavailable'],503,$headers);
        }
        return $status===null ? response()->json(['error'=>'not_found'],404,$headers)
            : response()->json($status,200,$headers);
    }
}
