<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Tymon\JWTAuth\Facades\JWTAuth;
use Tymon\JWTAuth\Exceptions\JWTException;

class JwtMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        try {
            if (!$request->hasHeader('Authorization')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Authorization header missing',
                ], 401);
            }

            JWTAuth::parseToken()->authenticate();

            // A 3D planner token opens one scan, on the planner routes only.
            if (JWTAuth::getPayload()->get('planner')) {
                return response()->json([
                    'success' => false,
                    'message' => 'This token is only valid for the 3D planner',
                ], 403);
            }
        } catch (JWTException $e) {

            return response()->json([
                'success' => false,
                'message' => 'Token invalid or expired',
                'error' => $e->getMessage(),
            ], 401);
        } catch (\PDOException | \Illuminate\Database\QueryException $e) {
            // Database unreachable — not an auth problem. Return 503 so clients retry instead of logging out.
            report($e);

            return response()->json([
                'success' => false,
                'message' => 'Service temporarily unavailable, please retry',
            ], 503);
        } catch (\Exception $e) {

            return response()->json([
                'success' => false,
                'message' => 'Authentication failed',
                'error' => $e->getMessage(),
            ], 401);
        }

        return $next($request);
    }
}
