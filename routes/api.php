<?php

use ElgiborSolution\Authentication\Http\Controllers\ActivationController;
use ElgiborSolution\Authentication\Http\Controllers\AuthController;
use ElgiborSolution\Authentication\Http\Controllers\MenuController;
use ElgiborSolution\Authentication\Http\Controllers\PermissionController;
use ElgiborSolution\Authentication\Http\Controllers\RoleController;
use ElgiborSolution\Authentication\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;

// Loaded inside PackageRoutes::api('authentication'): paths are relative to
// authentication.routes.prefix (default `api`), group middleware = routes.middleware.

Route::post('login', [AuthController::class, 'login'])
    ->middleware(array_filter([config('authentication.login_throttle') ? 'throttle:'.config('authentication.login_throttle') : null]));
Route::post(config('authentication.two_factor.uri', 'login/two-factor'), [AuthController::class, 'twoFactorLogin'])
    ->middleware('throttle:authentication-two-factor');

// Activation of provisioned users (one-time code), guests only
Route::post('activate', [ActivationController::class, 'activate'])->middleware('throttle:authentication-activation');
Route::post('activate/resend', [ActivationController::class, 'resend'])->middleware('throttle:authentication-activation-resend');

Route::middleware('auth:api')->group(function () {
    // Auth
    Route::post('logout', [AuthController::class, 'logout']);
    Route::get('me', [AuthController::class, 'me']);
    Route::post('reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');

    // Two-Step Login: step 2 (tenant login) — only registered when enabled
    if (config('authentication.two_step_login.enabled', false)) {
        Route::post(
            config('authentication.two_step_login.tenant_login_uri', 'tenant-login'),
            [AuthController::class, 'tenantLogin']
        );
    }

    // Roles & permissions (read)
    Route::apiResource('roles', RoleController::class)->only(['index', 'show']);
    Route::apiResource('permissions', PermissionController::class)->only(['index']);

    // Administration: each route needs the configured Module.Resource.Action permission
    $can = fn (string $key) => 'can:'.config('authentication.permissions.'.$key);

    Route::post('user/{uuid}/reset-password', [AuthController::class, 'resetOtherUserPassword'])->middleware($can('users_reset_password'));
    Route::get('user/password-status/{uuid}', [UserController::class, 'passwordStatus'])->middleware($can('users_view'));
    Route::post('user/{uuid}/activation/resend', [ActivationController::class, 'resendFor'])->middleware([$can('users_resend_activation'), 'throttle:10,1']);

    Route::post('roles', [RoleController::class, 'store'])->middleware($can('roles_create'));
    Route::match(['put', 'patch'], 'roles/{role}', [RoleController::class, 'update'])->middleware($can('roles_edit'));
    Route::put('roles/status/{id}', [RoleController::class, 'status'])->middleware($can('roles_edit'));
    Route::delete('roles/{role}', [RoleController::class, 'destroy'])->middleware($can('roles_delete'));
    Route::patch('permissions/{id}/toggle-status', [PermissionController::class, 'toggleStatus'])->middleware($can('permissions_edit'));

    // Menu: own tree, and admin rows (write permission depends on the row: Edit = own tenant, Manage = base)
    Route::get('me/menu', [MenuController::class, 'me']);
    Route::get('menus', [MenuController::class, 'index'])->middleware($can('menus_view'));
    Route::post('menus', [MenuController::class, 'store']);
    Route::patch('menus/{id}', [MenuController::class, 'update']);
    Route::delete('menus/{id}', [MenuController::class, 'destroy']);
});
