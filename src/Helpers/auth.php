<?php

use Condoedge\Utils\Kompo\Elements\ValidatedInput;
use Kompo\Auth\Models\Plugins\HasSecurity;
use Kompo\Auth\Models\Teams\Permission;
use Kompo\Auth\Models\Teams\PermissionTypeEnum;
use Kompo\Auth\Support\ElementPermissionCache;
use Kompo\Auth\Teams\Cache\UserContextCache;
use Kompo\Auth\Teams\Contracts\PermissionResolverInterface;
use Kompo\Auth\Teams\Security\SecurityBypassService;
use Kompo\Date;
use Kompo\Elements\Field;
use Kompo\Place;
use Condoedge\Utils\Models\Model;
use Illuminate\Auth\Events\Registered;

if (!function_exists('systemUserId')) {
    /**
     * Get the system user ID from config
     */
    function systemUserId()
    {
        return config('kompo-auth.system_user_id', 1);
    }
}

if (!function_exists('systemUser')) {
    /**
     * Get the system user model instance
     */
    function systemUser()
    {
        return \Kompo\Auth\Facades\UserModel::find(systemUserId());
    }
}

if (!function_exists('fireRegisteredEvent')) {
    /**
     * Fire the Registered event for the current user
     * This is used to trigger any post-registration logic
     */
    function fireRegisteredEvent()
    {
        event(new Registered(auth()->user()));
    }
}

/**
 * Optimized permission checking with caching
 * 
 * @param Model|string $id the permission key or model instance in case of a model
 */
function checkAuthPermission($id, $type = PermissionTypeEnum::READ, $specificTeamId = null, $specificModel = null): bool
{
    if (globalSecurityBypass()) {
        return true;
    }

    if ($specificModel?->isSecurityBypassRequired()) {
        return true;
    }

    if (!auth()->user()) {
        return false;
    }

    // Use the optimized permission resolver
    $resolver = app(PermissionResolverInterface::class);
    return $resolver->userHasPermission(
        auth()->id(),
        $id,
        $type,
        $specificTeamId
    );
}

/**
 * Global security bypass check with caching
 */
if (!function_exists('globalSecurityBypass')) {
    function globalSecurityBypass(): bool
    {
        if (app()->bound('kompo-auth.security-bypass')) {
            return (bool) app()->make('kompo-auth.security-bypass')();
        }

        return (bool) kompoAuthSecurityConfig('bypass.global', false);
    }
}

if (!function_exists('kompoAuthSecurityConfig')) {
    /**
     * Read a security config value from the per-concern tree
     * (`kompo-auth.security.{path}`). Thin wrapper over `config()` — kept as a
     * single entry point so every security-config read is greppable and the
     * tree shape is the only surface.
     *
     * Examples:
     *   kompoAuthSecurityConfig('read.enabled')            → bool
     *   kompoAuthSecurityConfig('read.current_team')       → 'auto' | 'opt-in' | 'off'
     *   kompoAuthSecurityConfig('bypass.global', false)    → bool
     *   kompoAuthSecurityConfig('fields.gate_inserts')     → bool
     */
    function kompoAuthSecurityConfig(string $path, $default = null)
    {
        return config('kompo-auth.security.' . $path, $default);
    }
}

if (!function_exists('permissionMustBeAuthorized')) {
    function permissionMustBeAuthorized($permissionKey)
    {
        if (globalSecurityBypass()) {
            return false;
        }

        if (!Permission::findByKey($permissionKey) && !kompoAuthSecurityConfig('permission.unknown_keys.enforce_in_scope', false)) {
            return false;
        }

        return true;
    }
}

if (!function_exists('routeIsByPassed')) {
    function routeIsByPassed()
    {
        try {
            $path = request()->path();
            // Only a Kompo call is matched against its referrer's route: any other request is not bypassed here.
            $currentRoute = null;

            if ($path == '_kompo') {
                $referrerRoute = request()->headers->get('referer');

                if (!$referrerRoute) {
                    return false;
                }

                $currentRoute = app('router')->getRoutes()->match(app('request')->create($referrerRoute));
            }

            if (!$currentRoute) {
                return false;
            }

            return in_array(
                'disable-automatic-security',
                $currentRoute->middleware()
            );
        } catch (\Exception $e) {
            return false;
        }
    }
}

/**
 * Bypass security for current request context
 */
if (!function_exists('bypassSecurityInThisRunningContext')) {
    function bypassSecurityInThisRunningContext(): void
    {
        app()->bind('kompo-auth.security-bypass', function ($app) {
            return function () {
                return true;
            };
        });
    }
}

/**
 * Optimized current team role retrieval
 */
if (!function_exists('currentTeamRole') && config('kompo-auth.root-security', true)) {
    function currentTeamRole()
    {
        if (!auth()->user()) {
            return null;
        }

        HasSecurity::enterBypassContext();
        try {
            if (!auth()->user()->currentTeamRole || !auth()->user()->currentTeamRole->roleRelation) {
                if (method_exists(auth()->user(), 'switchToFirstTeamRole')) {
                    auth()->user()->switchToFirstTeamRole();
                }
            }

            return app(UserContextCache::class)->currentTeamRole(
                auth()->id(),
                fn() => auth()->user()->currentTeamRole
            );
        } finally {
            HasSecurity::exitBypassContext();
        }
    }
}

/**
 * Optimized current team retrieval
 */
if (!function_exists('currentTeam') && config('kompo-auth.root-security', true)) {
    function currentTeam()
    {
        $user = auth()->user();
        if (!$user) return null;

        HasSecurity::enterBypassContext();
        try {
            $currentTeam = app(UserContextCache::class)->currentTeam(
                auth()->id(),
                fn() => currentTeamRole()?->team
            );

            if (!$currentTeam && method_exists($user, 'resetToValidTeamRole')) {
                $user->resetToValidTeamRole();
            }

            return $currentTeam;
        } finally {
            HasSecurity::exitBypassContext();
        }
    }
}


/**
 * Optimized current team ID retrieval
 */
if (!function_exists('currentTeamId') && config('kompo-auth.root-security', true)) {
    function currentTeamId()
    {
        return currentTeam()?->id;
    }
}

/**
 * Check if current user is super admin with caching
 */
if (!function_exists('isAppSuperAdmin') && config('kompo-auth.root-security', true)) {
    function isAppSuperAdmin(): bool
    {
        if (!auth()->user()) {
            return false;
        }

        $isSuperAdmin = app(UserContextCache::class)->isSuperAdmin(
            auth()->id(),
            fn() => auth()->user()->isSuperAdmin()
        );

        return $isSuperAdmin;
    }
}

/**
 * Batch permission checking for multiple resources
 */
if (!function_exists('batchCheckPermissions')) {
    function batchCheckPermissions(array $permissions, PermissionTypeEnum $type = PermissionTypeEnum::READ): array
    {
        if (globalSecurityBypass()) {
            return array_fill_keys($permissions, true);
        }

        if (!auth()->user()) {
            return array_fill_keys($permissions, false);
        }

        $resolver = app(PermissionResolverInterface::class);
        $results = [];

        foreach ($permissions as $permission) {
            $results[$permission] = $resolver->userHasPermission(
                auth()->id(),
                $permission,
                $type
            );
        }

        return $results;
    }
}

/**
 * Performance-optimized macro extensions
 */
\Kompo\Elements\BaseElement::macro('checkAuth', function ($id, $type = PermissionTypeEnum::READ, $specificTeamId = null, $returnNullInstead = false, $specificModel = null) {
    $cacheKey = $id . '|' . $type->value . '|' . ($specificTeamId ?? 'null') . '|' . (auth()->id() ?? 'guest') . '|' . ($specificModel?->getKey() ?? 'null');
    $hasPermission = ElementPermissionCache::remember(
        $cacheKey,
        fn() => checkAuthPermission($id, $type, $specificTeamId, $specificModel)
    );

    if ($hasPermission) {
        return $this;
    }

    if ($returnNullInstead) {
        return null;
    }

    return (new ($this::class))->class('hidden');
});

\Kompo\Elements\BaseElement::macro('checkAuthAny', function (array $permissions,$type = PermissionTypeEnum::READ, $specificTeamId = null) {
    foreach ($permissions as $perm) {
        if (checkAuthPermission($perm, $type, $specificTeamId)) {
            return $this;
        }
    }

    return (new ($this::class))->class('hidden');
});

\Kompo\Elements\BaseElement::macro('checkAuthWrite', function ($id, $specificTeamId = null, $returnNullInstead = false, $specificModel = null) {
    return $this->checkAuth($id, PermissionTypeEnum::WRITE, $specificTeamId, $returnNullInstead, $specificModel);
});

Field::macro('readOnlyIfNotAuth', function ($id, $specificTeamId = null, $specificModel = null) {
    $cacheKey = $id . '|write|' . ($specificTeamId ?? 'null') . '|' . (auth()->id() ?? 'guest') . '|' . ($specificModel?->getKey() ?? 'null');
    $hasPermission = ElementPermissionCache::remember(
        $cacheKey,
        fn() => checkAuthPermission($id, PermissionTypeEnum::WRITE, $specificTeamId, $specificModel)
    );

    if ($hasPermission) {
        return $this;
    }

    return $this->readOnly()->disabled()->class('!opacity-60');
});

Field::macro('hashIfNotAuth', function ($id, $specificTeamId = null, $minChars = 12, $specificModel = null) {
    $cacheKey = $id . '|read|' . ($specificTeamId ?? 'null') . '|' . (auth()->id() ?? 'guest') . '|' . ($specificModel?->getKey() ?? 'null');
    $hasPermission = ElementPermissionCache::remember(
        $cacheKey,
        fn() => checkAuthPermission($id, PermissionTypeEnum::READ, $specificTeamId, $specificModel)
    );

    if ($hasPermission) {
        return $this;
    }

    $this->value = str_pad(preg_replace('/.*/', '*', $this->value), $minChars, '*');

    $classesThatRequiresInputInstance = [Place::class, ValidatedInput::class, Date::class];

    foreach ($classesThatRequiresInputInstance as $class) {
        if ($this instanceof $class) {
            return _Input($this->label)->value($this->value)->name('restricted_input', false);
        }
    }


    return $this;
});

Field::macro('hashAndReadOnlyIfNotAuth', function ($id, $specificTeamId = null, $minChars = 12, $specificModel = null) {
    return $this->hashIfNotAuth("{$id}.sensibleColumns", $specificTeamId, minChars: $minChars, specificModel: $specificModel)->readOnlyIfNotAuth($id, $specificTeamId, specificModel: $specificModel)->readOnlyIfNotAuth("{$id}.sensibleColumns", $specificTeamId, specificModel: $specificModel);
});

\Kompo\Html::macro('hashIfNotAuthHtml', function ($id, $specificTeamId = null, $minChars = 12, $specificModel = null) {
    $cacheKey = $id . '|read|' . ($specificTeamId ?? 'null') . '|' . (auth()->id() ?? 'guest') . '|' . ($specificModel?->getKey() ?? 'null');
    $hasPermission = ElementPermissionCache::remember(
        $cacheKey,
        fn() => checkAuthPermission($id, PermissionTypeEnum::READ, $specificTeamId, $specificModel)
    );

    if ($hasPermission) {
        return $this;
    }

    $this->label = str_pad(preg_replace('/.*/', '*', $this->label), $minChars, '*');

    return $this;
});

/**
 * Optimized user info functions with caching
 */
if (!function_exists('authUser')) {
    function authUser()
    {
        return auth()->user();
    }
}

if (!function_exists('authId')) {
    function authId()
    {
        return authUser()?->id;
    }
}

/**
 * Memory-efficient role checking
 */
if (!function_exists('isTeamOwner') && config('kompo-auth.root-security', true)) {
    function isTeamOwner(): bool
    {
        return authUser()?->isTeamOwner() ?? false;
    }
}

/**
 * Clear all auth-related static caches
 */
if (!function_exists('clearAuthStaticCache')) {
    function clearAuthStaticCache(): void
    {
        app(UserContextCache::class)->clear();
    }
}

/**
 * Performance monitoring helpers
 */
if (!function_exists('startPermissionTimer')) {
    function startPermissionTimer(string $operation): void
    {
        if (config('kompo-auth.monitor-performance', false)) {
            app('permission-performance-monitor')->startTimer($operation);
        }
    }
}

if (!function_exists('endPermissionTimer')) {
    function endPermissionTimer(string $operation): array
    {
        if (config('kompo-auth.monitor-performance', false)) {
            return app('permission-performance-monitor')->endTimer($operation);
        }

        return [];
    }
}

/**
 * Enhanced validation rule functions
 */
if (!function_exists('registerRules') && config('kompo-auth.root-security', true)) {
    function registerRules(): array
    {
        if (config('kompo-auth.register-rules')) {
            return config('kompo-auth.register-rules');
        }

        return array_merge(namesRules(), [
                'password' => passwordRules(),
                'terms' => ['required', 'accepted'],
        ]);
    }
}

if (!function_exists('namesRules') && config('kompo-auth.root-security', true)) {
    function namesRules(): array
    {
        return config('kompo-auth.register_with_first_last_name') ? [
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
        ] : [
            'name' => ['required', 'string', 'max:255'],
        ];
    }
}

if (!function_exists('passwordRules') && config('kompo-auth.root-security', true)) {
    function passwordRules(): array
    {
        $passwordRules = new \Laravel\Fortify\Rules\Password();
        $rules = [
            'required',
            'string',
            $passwordRules->requireUppercase()->requireNumeric()->requireSpecialCharacter(),
            'confirmed'
        ];

        return $rules;
    }
}

if (!function_exists('passwordRequirements')) {
    /** What passwordRules() enforces, worded for the person choosing the password. */
    function passwordRequirements(): array
    {
        return [
            __('auth-password-requirement-length', ['length' => 8]),
            __('auth-password-requirement-uppercase'),
            __('auth-password-requirement-number'),
            __('auth-password-requirement-special-character'),
        ];
    }
}

if (!function_exists('baseEmailRules') && config('kompo-auth.root-security', true)) {
    function baseEmailRules(): array
    {
        return ['required', 'string', 'email', 'max:255'];
    }
}

/**
 * Optimize memory by using more efficient caching for frequently called functions
 */
if (!function_exists('currentTeamRoleId') && config('kompo-auth.root-security', true)) {
    function currentTeamRoleId()
    {
        return currentTeamRole()?->id;
    }
}

/**
 * Cleanup function for memory management
 */
if (!function_exists('cleanupAuthHelperCache')) {
    function cleanupAuthHelperCache(): void
    {
        // This function can be called to clear all static caches
        // Useful in long-running processes or testing
        clearAuthStaticCache();

        // Clear resolver cache if needed
        if (app()->bound(PermissionResolverInterface::class)) {
            app(PermissionResolverInterface::class)->clearAllCache();
        }
    }
}

/**
 * Execute a callback in bypass context to prevent infinite loops
 * This is useful when querying related models for security checks
 */
if (!function_exists('executeInBypassContext')) {
    function executeInBypassContext(callable $callback)
    {
        $wasInBypassContext = HasSecurity::isInBypassContext();

        if (!$wasInBypassContext) {
            HasSecurity::enterBypassContext();
        }

        try {
            return $callback();
        } finally {
            if (!$wasInBypassContext) {
                HasSecurity::exitBypassContext();
            }
        }
    }
}

/**
 * Execute a callback without the console bypass (`security.bypass.console`).
 * For a queue job doing a logged-in user's work (an export): reads, permission
 * checks and field protection are that user's, as in their web request.
 * `executeInBypassContext()` inside the callback still bypasses.
 */
if (!function_exists('executeWithoutConsoleBypass')) {
    function executeWithoutConsoleBypass(callable $callback)
    {
        if (!app()->runningInConsole()) {
            return $callback();
        }

        SecurityBypassService::suspendConsoleBypass();

        try {
            return $callback();
        } finally {
            SecurityBypassService::resumeConsoleBypass();
        }
    }
}

/**
 * Check if we're currently in a bypass context
 */
if (!function_exists('isInBypassContext')) {
    function isInBypassContext(): bool
    {
        return HasSecurity::isInBypassContext();
    }
}

/**
 * Safely query related models for security checks
 * This prevents field protection from triggering during security bypass logic
 */
if (!function_exists('safeSecurityQuery')) {
    function safeSecurityQuery(callable $queryCallback)
    {
        return executeInBypassContext($queryCallback);
    }
}

/**
 * Batch load field protection permissions for a collection
 * Use this before accessing sensitive fields on multiple models to prevent N+1 queries
 *
 * @param \Illuminate\Support\Collection|array $models
 * @param int|null $userId
 * @return void
 */
if (!function_exists('batchLoadFieldProtection')) {
    function batchLoadFieldProtection($models)
    {
        return HasSecurity::batchLoadFieldProtectionPermissions($models);
    }
}

/**
 * A Kompo action expects a kompo response — a 302 would be followed by the XHR and the
 * login page swallowed as its payload. Everything else, including Kompo's own turbo
 * navigation, expects HTML. Only an action carries Kompo's header.
 */
if (!function_exists('kompoAwareRedirect')) {
    function kompoAwareRedirect(string $url)
    {
        return request()->header(\Kompo\Core\KompoAction::$key)
            ? response()->kompoRedirect($url)
            : redirect()->to($url);
    }
}
