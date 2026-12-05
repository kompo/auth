<?php

namespace Kompo\Auth\Models\Teams;

use Kompo\Auth\Facades\RoleModel;
use Condoedge\Utils\Models\Model;
use Illuminate\Support\Facades\Log;
use Kompo\Auth\Contracts\Security\HasOwnedRecords;
use Kompo\Auth\Events\TeamRoleTerminated;
use Kompo\Auth\Contracts\Security\ScopedToTeam;
use Kompo\Auth\Models\Concerns\Security\BelongsToOneTeam;
use Kompo\Auth\Models\Concerns\Security\OwnedByUserIdColumn;
use Kompo\Auth\Models\Teams\Permission;
use Kompo\Auth\Models\Teams\Roles\Role;
use Kompo\Auth\Teams\Cache\PermissionCacheInvalidator;
use Kompo\Auth\Teams\Cache\PermissionDefinitionCache;
use Kompo\Auth\Teams\Contracts\TeamHierarchyInterface;
use Kompo\Auth\Teams\Roles\TeamRoleAssignmentGuardFacade;
use Kompo\Auth\Teams\TeamHierarchyRoleProcessor;

class TeamRole extends Model implements ScopedToTeam, HasOwnedRecords
{
    use OwnedByUserIdColumn;
    use BelongsToOneTeam;
    use \Kompo\Auth\Models\Teams\BelongsToTeamTrait;
    use \Kompo\Auth\Models\Traits\BelongsToUserTrait;

    public const ROLES_DELIMITER = ',';

    protected $casts = [
        'role_hierarchy' => RoleHierarchyEnum::class,
    ];

    public static function booted()
    {        
        //global scope to only get valid team roles. 
        // Since teamRole it's a functional over visual entity
        // I prefer to not return suspended or terminated team roles by default, and instead handle it in the places where we need to get all team roles (like in the team role management page).
        static::addGlobalScope('validTeamRole', function ($builder) {
            static::applyValidConditions($builder);
        });

        static::saving(function ($teamRole) {
            if (!$teamRole->getAttribute('_skipAssignmentGuard')
                && ($teamRole->isDirty('role') || $teamRole->isDirty('user_id') || $teamRole->isDirty('team_id'))) {
                TeamRoleAssignmentGuardFacade::assertCanAssign(auth()->user(), $teamRole);
            }

            // Hierarchy children keep the DIRECT set by createChildForHierarchy, or each visit widens access.
            if ($teamRole->isDirty('role') && !$teamRole->parent_team_role_id) {
                $role = RoleModel::find($teamRole->role);
                $teamRole->role_hierarchy = $role
                    ? static::catchRightHiearchyBasedOnRole($role)
                    : RoleHierarchyEnum::DIRECT;
            }

            $teamRole->offsetUnset('_skipAssignmentGuard');
        });

        static::saved(function ($teamRole) {
            $teamRole->cascadeLifecycleToDescendants();
            $teamRole->clearCache();
        });

        static::deleted(function ($teamRole) {
            // Materialized descendants only exist because of this root; drop them with it.
            // (The parent_team_role_id FK is onDelete('set null'), which would otherwise
            //  leave them behind as orphaned, still-active roles.)
            static::withoutGlobalScope('validTeamRole')
                ->where('parent_team_role_id', $teamRole->id)
                ->delete();

            $teamRole->clearCache();
        });
    }

    /**
     * Propagate a lifecycle change (terminate / suspend / re-activate) to the
     * materialized descendant roles (rows with parent_team_role_id = this->id).
     *
     * Without this, terminating or suspending a cascading root leaves its descendants
     * active: they bypass the `validTeamRole` global scope, keep granting access to the
     * subtree, and make the role reappear in the team role switcher.
     */
    protected function cascadeLifecycleToDescendants(): void
    {
        foreach (['terminated_at', 'suspended_at'] as $column) {
            if (! $this->wasChanged($column)) {
                continue;
            }

            // withoutGlobalScope so re-activation (removeSuspention) also reaches
            // children that are currently suspended/terminated.
            static::withoutGlobalScope('validTeamRole')
                ->where('parent_team_role_id', $this->id)
                ->update([$column => $this->$column]);
        }
    }

    protected function clearCache()
    {
        app(PermissionCacheInvalidator::class)->teamRoleChanged($this);
    }

    /* RELATIONS */
    public function permissions()
    {
        return $this->belongsToMany(Permission::class)->withPivot('permission_type');
    }

    public function validPermissions()
    {
        return $this->permissions()->wherePivot('permission_type', '!=', PermissionTypeEnum::DENY);
    }

    public function deniedPermissions()
    {
        return $this->permissions()->wherePivot('permission_type', PermissionTypeEnum::DENY);
    }

    public function roleRelation()
    {
        // We need to use the withoutGlobalScope because it's required to get the permissions so we would be getting an infinite loop.
        // The user shouldn't get the TeamRole if not allowed so he won't access here if he doesn't have the permission.
        return $this->belongsTo(RoleModel::getClass(), 'role')->withoutGlobalScope('authUserHasPermissions');
    }

    public function team()
    {
        // We need to use the withoutGlobalScope because it's required to get the permissions so we would be getting an infinite loop.
        // The user shouldn't get the TeamRole if not allowed so he won't access here if he doesn't have the permission.
        return $this->belongsTo(config('kompo-auth.team-model-namespace'))->withoutGlobalScope('authUserHasPermissions');
    }

    /* SCOPES */
    public function scopeRelatedToTeam($query, $teamId = null)
    {
        $query->when($teamId, fn($q) => $q->where('team_id', $teamId));
    }

    public function scopeSearch($query, $search)
    {
        $query->whereHas('user', fn($q) => $q->search($search))
            ->orWhereHas('team', fn($q) => $q->search($search))
            ->orWhereHas('roleRelation', fn($q) => $q->search($search));
    }

    public function scopeWithValidTeamAndRole($query)
    {
        $query->has('team')->has('roleRelation');
    }

    public function scopeValid($query)
    {
        static::applyValidConditions($query);
            
        $query->withValidTeamAndRole();
    }

    /**
     * Single source of truth for "active" team roles (not terminated, not suspended).
     * Shared by the `validTeamRole` global scope, scopeValid(), and the set-based
     * permission queries in PermissionResolver so the definition never drifts.
     * Pass $alias to qualify the columns when the table is aliased (e.g. 'tr').
     */
    public static function applyValidConditions($query, ?string $alias = 'team_roles'): void
    {
        $prefix = $alias ? $alias . '.' : '';

        $query->whereNull($prefix . 'terminated_at')->whereNull($prefix . 'suspended_at')
            ->whereNull($prefix . 'deleted_at');
    }

    /**
     * Get the query for valid permissions for the team role.
     * This includes permissions defined directly on the team role and those inherited from the role relation.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public function validPermissionsQuery()
    {
        return $this->validPermissions()
            ->selectRaw(constructComplexPermissionKeySql('permission_team_role') . ', permission_key, permissions.id')
            ->union(
                $this->roleRelation->validPermissionsQuery()
            )->getQuery();
    }

    /**
     * Get the query for denied permissions for the team role.
     * This includes permissions denied directly on the team role and those inherited from the role relation.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    public function deniedPermissionsQuery()
    {
        return Permission::fromSub($this->deniedPermissions()->getQuery()
            ->selectRaw('permissions.id, permissions.permission_key, permissions.deleted_at')
            ->unionAll(
                $this->roleRelation->deniedPermissionsQuery()->selectRaw('permissions.id, permissions.permission_key, permissions.deleted_at'),
            ), 'permissions')->getQuery();
    }

    /**
     * Get the query for all permission keys excluding the denied ones.
     * If the user has many team roles we should merge it, so we can get all denied permissions.
     * ! DISABLED FOR NOW. BECAUSE WE COULD'T KNOW IF WE GET A PERMISSIONS DENIED BY ONE ROLE.
     *
     * @return \Illuminate\Database\Query\Builder
     */
    private function getAllPermissionsKeysQuery()
    {
        return Permission::fromSub($this->validPermissionsQuery()->getQuery()
            ->whereNotIn(
                'permissions.id',
                $this->deniedPermissionsQuery()->pluck('permissions.id')
            )->distinct(), 'permissions')->getQuery();
    }

    /**
     * Get all permission keys excluding the denied ones, cached for 180 minutes.
     * If the user has many team roles we should merge it, so we can get all denied permissions.
     * ! DISABLED FOR NOW. BECAUSE WE COULD'T KNOW IF WE GET A PERMISSIONS DENIED BY ONE ROLE.
     *
     * @return \Illuminate\Support\Collection
     */
    private function getAllPermissionsKeys()
    {
        return app(PermissionDefinitionCache::class)->teamRolePermissionKeys(
            $this,
            fn() => $this->getAllPermissionsKeysQuery()->pluck('complex_permission_key')
        );
    }

    /**
     * Check if the team role denies a specific permission.
     *
     * @param string $permissionKey
     * @return bool
     */
    public function denyingPermission($permissionKey)
    {
        return $this->deniedPermissionsQuery()
            ->where('permission_key', $permissionKey)
            ->exists();
    }

    /**
     * Check if the team role has a specific permission.
     * ! DISABLED FOR NOW. BECAUSE WE COULD'T KNOW IF WE GET A PERMISSIONS DENIED BY ONE ROLE.
     *
     * @param string $permissionKey
     * @param PermissionTypeEnum $type
     * @return bool
     */
    public function hasPermission($permissionKey, PermissionTypeEnum $type = PermissionTypeEnum::ALL)
    {
        return $this->getAllPermissionsKeys()
            ->first(fn($pk) => getPermissionKey($pk) == $permissionKey && PermissionTypeEnum::hasPermission(getPermissionType($pk), $type));
    }

    /**
     * Get the query for all permission keys for multiple team roles, excluding the denied ones.
     *
     * @param \Illuminate\Support\Collection $teamRoles
     * @return \Illuminate\Database\Query\Builder
     */
    public static function getAllPermissionsKeysForMultipleRolesQuery($teamRoles)
    {
        if (!$teamRoles->count()) {
            return Permission::whereRaw('1=0')->selectRaw('0 as complex_permission_key');
        }

        $roles = Role::whereIn('roles.id', $teamRoles->unique('role')->pluck('role'))->get();

        // First we filter by role. We was using validPermissionsQuery of this class. But we was querying many times the same role.
        $validPermissionsQuery = $roles->reduce(function ($acc, $role) {
            return $acc->union($role->validPermissionsQuery());
        }, $roles->get(0)->validPermissionsQuery());

        // Then we filter by team role. We was using validPermissionsQuery of this class but we separated it to avoid querying the same role many times.
        $validPermissionsQuery->union(
            PermissionTeamRole::whereIn('team_role_id', $teamRoles->pluck('id'))
                ->join('permissions', 'permissions.id', '=', 'permission_team_role.permission_id')
                ->selectRaw(constructComplexPermissionKeySql('permission_team_role') . ', permission_key, permissions.id'),
        );

        // First we filter by role. We was using deniedPermissionsQuery of this class. But we was querying many times the same role.
        $deniedPermissionsQuery = $roles->reduce(function ($acc, $role) {
            return $acc->union($role->deniedPermissionsQuery()->select('permissions.id'));
        }, $roles->get(0)->deniedPermissionsQuery()->select('permissions.id'));

        // Then we filter by team role. We was using deniedPermissionsQuery of this class but we separated it to avoid querying the same role many times.
        $deniedPermissionsQuery->union(
            PermissionTeamRole::whereIn('team_role_id', $teamRoles->pluck('id'))
                ->select('permission_id'),
        );

        return $validPermissionsQuery
            ->whereNotIn('permissions.id', $deniedPermissionsQuery->select('permissions.id'))
            ->distinct('complex_permission_key');
    }

    /**
     * Get all permission keys for multiple team roles, excluding the denied ones.
     *
     * @param \Illuminate\Support\Collection $teamRoles
     * @return \Illuminate\Support\Collection
     */
    public static function getAllPermissionsKeysForMultipleRoles($teamRoles)
    {
        return static::getAllPermissionsKeysForMultipleRolesQuery($teamRoles)
            ->pluck('complex_permission_key');
    }

    /* CALCULATED FIELDS */
    public function getRoleName()
    {
        return $this->roleRelation?->name ?: $this->role;
    }

    public function getTeamAndRoleLabel()
    {
        return $this->team->team_name . ' - ' . $this->getRoleName();
    }

    public function getRoleHierarchyAccessDirect()
    {
        return $this->role_hierarchy->accessGrant();
    }

    public function getRoleHierarchyAccessBelow()
    {
        return $this->role_hierarchy->accessGrantBelow();
    }

    public function getRoleHierarchyAccessNeighbors()
    {
        return $this->role_hierarchy->accessGrantNeighbours();
    }

    public function getStatusAttribute()
    {
        return TeamRoleStatusEnum::getFromTeamRole($this);
    }

    /**
     * Getting all teams that the team role has access to.
     * The team role could have hierarchy access to multiple teams (neighbors, children, etc).
     */
    public function getAllTeamsWithAccess()
    {
        $hierarchyService = app(TeamHierarchyInterface::class);
        $teams = collect([$this->team->id]);

        if ($this->getRoleHierarchyAccessBelow()) {
            $descendants = $hierarchyService->getDescendantTeamIds($this->team->id);
            $teams = $teams->concat($descendants);
        }

        if ($this->getRoleHierarchyAccessNeighbors()) {
            $siblings = $hierarchyService->getSiblingTeamIds($this->team->id);
            $teams = $teams->concat($siblings);
        }

        return $teams->unique();
    }

    public function getAllHierarchyTeamsIds($search = '')
    {
        $roleProcessor = app(TeamHierarchyRoleProcessor::class);
        $teams = collect([$this->team->id => $this->role]);

        if ($search && !str_contains(strtolower($this->team->team_name), strtolower($search))) {
            $teams = collect();
        }

        if ($this->getRoleHierarchyAccessBelow()) {
            $descendantsWithRole = $roleProcessor->descendantsWithRole(
                $this->team->id,
                $this->role,
                $search,
            );

            $teams = $teams->union($descendantsWithRole);
        }

        if ($this->getRoleHierarchyAccessNeighbors()) {
            $teams = $teams->union(
                $roleProcessor->siblingsWithRole($this->team->id, $this->role, $search)
            );
        }

        return $teams;
    }

    public function getAccessibleTeamsOptimized()
    {
        return collect(
            app(\Kompo\Auth\Teams\Contracts\PermissionResolverInterface::class)
                ->getTeamRoleAccessibleTeams($this)
        );
    }

    public static function catchRightHiearchyBasedOnRole($role)
    {
        $hierarchies = [RoleHierarchyEnum::DIRECT];

        if ($role->accept_roll_to_child) {
            array_push($hierarchies, RoleHierarchyEnum::DIRECT_AND_BELOW);
        }

        if ($role->accept_roll_to_neighbourg) {
            array_push($hierarchies, RoleHierarchyEnum::DIRECT_AND_NEIGHBOURS);
        }

        return RoleHierarchyEnum::getFinal($hierarchies);
    }

    public function hasAccessToTeam($teamId)
    {
        if ($this->team_id == $teamId) {
            return true;
        }

        $hierarchyService = app(TeamHierarchyInterface::class);

        if ($this->getRoleHierarchyAccessBelow() && $hierarchyService->isDescendant($this->team->id, $teamId)) {
            return true;
        }

        if (
            $this->getRoleHierarchyAccessNeighbors()
            && $hierarchyService->getSiblingTeamIds($this->team->id)->contains($teamId)
        ) {
            return true;
        }

        return false;
    }

    public function hasAccessToTeamOfMany($teamIds)
    {
        return collect($teamIds)->contains(fn($teamId) => $this->hasAccessToTeam($teamId));
    }

    /* ACTIONS */
    public function terminate()
    {
        $this->terminated_at = now();
        $this->save();

        event(new TeamRoleTerminated($this));

        // These are just temp roles created for allowing hierarchy access, so we should delete them when the parent is terminated.
        static::where('parent_team_role_id', $this->id)
            ->delete();
    }

    public function suspend()
    {
        $this->suspended_at = now();
        $this->save();
    }

    public function removeSuspention()
    {
        $this->suspended_at = null;
        $this->save();
    }

    public function save(array $options = []): void
    {
        if (!$this->id && !$this->parent_team_role_id && static::exceedsRoleLimit($this->role, $this->team_id)) {
            abort(403, __('auth.with-values.role-limit-exceeded', ['role' => $this->roleRelation->name, 'max' => $this->roleRelation->max_assignments_per_team]));

            Log::warning('Role limit exceeded for role: ' . $this->roleRelation->name . ' in team: ' . $this->team->team_name);
        }

        parent::save($options);
    }

    public static function exceedsRoleLimit($roleId, $teamId)
    {
        $role = RoleModel::find($roleId);

        if (is_null($role) || is_null($role->max_assignments_per_team)) {
            return false;
        }

        // Hierarchy children are visitors from a parent team, not assignments of this team.
        return $role->max_assignments_per_team <= static::where('role', $roleId)->where('team_id', $teamId)
            ->whereNull('parent_team_role_id')->asSystemOperation()->count();
    }

    public static function checkIfIsWarningEls($roleId, $teamId)
    {
        if (!$roleId || !$teamId) {
            return null;
        }

        $role = RoleModel::findOrFail($roleId);

        if (TeamRole::exceedsRoleLimit($roleId, $teamId)) {
            $baseQuery = TeamRole::where('role', $roleId)->with('user')->where('team_id', $teamId)->whereNull('parent_team_role_id');

            return _Card(
                _Html('auth-the-role-limit-exceeded')->class('text-lg'),
                _Html('auth-you-can-terminate-assignation-to-allow-more-assignments')->class('mb-4'),

                $role->max_assignments_per_team > 1 ? _Select()->name('remove_assignation_id')
                    ->options(
                        $baseQuery->get()
                            ->pluck('user.name', 'id')
                    )
                    : _Checkbox(__('auth-with-values-terminate-assignation-to', [
                        'user_name' => $baseQuery->first()?->user?->name ?: 'N/A'
                    ]))->name('remove_assignation', false),
            )->class('border-red-600 text-red-600 bg-red-100 p-4');
        }

        return null;
    }

    public static function manageTerminateAssignation($removeAssignation, $removeAssignationId, $roleId, $teamId, $terminateCallback = null)
    {
        if ($removeAssignation) {
            static::where('team_id', $teamId)
                ->where('role', $roleId)
                ->get()->each(function ($teamRole) use ($terminateCallback) {
                    if ($terminateCallback) {
                        $terminateCallback($teamRole);
                    } else {
                        $teamRole->terminate();
                    }
                });
        }

        if ($removeAssignationId) {
            $teamRole = TeamRole::where('id', $removeAssignationId)->firstOrFail();
            if ($terminateCallback) {
                $terminateCallback($teamRole);
            } else {
                $teamRole->terminate();
            }
        }
    }

    public static function manageTerminateAssignationFromRequest($terminateCallback = null)
    {
        static::manageTerminateAssignation(
            request('remove_assignation', false),
            request('remove_assignation_id', null),
            request('role', null) ?? request('role_id', null),
            request('team_id', null) ?? currentTeamId(),
            $terminateCallback
        );
    }

    public static function getParentHierarchyRole($teamId, $userId, $role = null)
    {
        return static::withValidTeamAndRole()->when($role, fn($q) => $q->where('role', $role))->where('user_id', $userId)->get()->first(
            fn($teamRole) => $teamRole->hasAccessToTeam($teamId)
        );
    }

    public static function getOrCreateForUser($teamId, $userId, $role)
    {
        $teamRole = static::where('team_id', $teamId)
            ->where('user_id', $userId)
            ->where('role', $role)
            ->first();

        if (!$teamRole) {
            $parentHierarchyRole = static::getParentHierarchyRole($teamId, $userId, $role);

            $teamRole = $parentHierarchyRole?->createChildForHierarchy($teamId, $userId);
        }

        return $teamRole;
    }

    public function createChildForHierarchy($teamId)
    {
        if (!$this->hasAccessToTeam($teamId)) {
            abort(403, __('auth-you-dont-have-access-to-this-team'));
        }

        $teamRole = new static;
        $teamRole->team_id = $teamId;
        $teamRole->user_id = $this->user_id;
        $teamRole->role = $this->role;
        $teamRole->parent_team_role_id = $this->id;
        $teamRole->role_hierarchy = RoleHierarchyEnum::DIRECT;
        $teamRole->_skipAssignmentGuard = true;
        $teamRole->systemSave();

        return $teamRole;
    }

    // We're using HasSecurity plugin that handles deleting event to manage security restrictions.
    public function deletable()
    {
        return true;
    }

    /* ELEMENTS */
    public static function roleHierarchySelect()
    {
        return _Select('Role hierarchy')->name('role_hierarchy')
            ->options(
                static::roleHierarchyOptions()
            );
    }

    public static function roleHierarchyOptions()
    {
        return RoleHierarchyEnum::optionsWithLabels();
    }

    public function statusPill()
    {
        return _Pill($this->status->label())->class($this->status->color());
    }
}
