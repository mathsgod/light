<?php

namespace Light\Framework\Type;

use Light\Framework\Type\Auth;
use Light\Rbac\Rbac;
use Light\Framework\App as LightApp;
use Light\Framework\Model\Config;
use Light\Framework\Model\CustomField;
use Light\Framework\Model\EventLog;
use Light\Framework\Model\MailLog;
use Light\Framework\Model\Notification;
use Light\Framework\Model\Permission;
use Light\Framework\Model\Role;
use Light\Framework\Model\SystemValue;
use Light\Framework\Model\Translate;
use Light\Framework\Model\User;
use Light\Framework\Model\UserLog;
use TheCodingMachine\GraphQLite\Annotations\Autowire;
use TheCodingMachine\GraphQLite\Annotations\Field;
use TheCodingMachine\GraphQLite\Annotations\InjectUser;
use TheCodingMachine\GraphQLite\Annotations\Logged;
use TheCodingMachine\GraphQLite\Annotations\Right;
use TheCodingMachine\GraphQLite\Annotations\Type;

#[Type]
class App
{
    #[Field(outputType: "mixed")]
    #[Logged]
    public function modelScreen(
        string $model,
        string $mode,
        #[Autowire] LightApp $app,
        #[InjectUser] User $user,
    ): array {
        return $app->getScreenRegistry()->resolve($model, $mode, $app, $user);
    }

    #[Field(outputType: "mixed")]
    #[Logged]
    public function resolveScreenRoute(string $path, #[Autowire] LightApp $app, #[InjectUser] User $user): ?array
    {
        return $app->getScreenRegistry()->resolveRoute($path, $app, $user);
    }

    #[Field]
    #[Logged]
    public function fs(): \Light\Framework\Type\Filesystem
    {
        return new \Light\Framework\Type\Filesystem();
    }

    #[Field(outputType: "mixed")]
    public function generate2FASecret(string $username, #[Autowire] LightApp $app): array
    {
        $user = User::Get(['username' => strtolower(trim($username))]);
        if (!$user) throw new \GraphQL\Error\Error('Password verification is required to set up two-factor authentication');
        return $app->getAuthentication()->beginTotp($user);
    }



    #[Field(outputType: "[mixed]")]
    public function getCustomFieldSchema(string $model)
    {

        $schemas = [];
        foreach (CustomField::Query(["model" => $model]) as $cf) {
            $schemas[] = $cf->getFormKitSchema();
        }

        return $schemas;



    }


    #[Field(outputType: "[String]")]
    #[Logged]
    public function getCustomFieldModels(#[Autowire] LightApp $app): array
    {
        $registry = $app->getCustomFieldRegistry();
        return array_values(array_filter(CustomField::models(), $registry->usesCustomFields(...)));
    }

    #[Field]
    public function getAuth(): Auth
    {
        return new Auth;
    }


    #[Field]
    #[Logged]
    /**
     * @return \Light\Framework\Model\Notification[]
     * @param ?mixed $filters
     */
    public function listNotification(#[InjectUser] User $user, $filters = null, ?string $sort = ''): \Light\Db\Query
    {
        $q = Notification::Query(['user_id' => $user->user_id]);
        return $q->filters($filters)->sort($sort);
    }

    #[Field]
    #[Logged]
    public function unreadNotificationCount(#[InjectUser] User $user): int
    {
        return Notification::Query(['user_id' => $user->user_id, 'is_read' => 0])->count();
    }

    #[Field]
    #[Logged]
    public function getRole(#[Autowire] Rbac $rbac, string $name): ?Role
    {
        if (!$rbac->hasRole($name)) return null;
        return Role::LoadByRole($rbac->getRole($name));
    }


    #[Field]
    public function getVersion(): string
    {
        return \Composer\InstalledVersions::getVersion("mathsgod/light");
    }

    #[Field]
    public function isValidPassword(string $password): bool
    {
        return (new System)->isValidPassword($password);
    }


    #[Field]
    public function hasFavorite(#[Autowire] LightApp $app): bool
    {
        return $app->hasFavorite();
    }


    #[Field]
    #[Logged]
    /**
     * @return \Light\Framework\Model\Translate[]
     */
    public function getTranslates(): array
    {
        return Translate::Query()->toArray();
    }


    #[Field]
    #[Logged]
    /**
     * @return \Light\Framework\Model\Translate[]
     */
    public function getI18nMessages(#[InjectUser] User $user): array
    {
        $language = $user->language ?? 'en';

        return Translate::Query(["language" => $language])->toArray();
    }


    #[Field(outputType: "mixed")]
    public function getLanguages()
    {
        return [
            ["name" => "English", "value" => "en"],
            ["name" => "中文", "value" => "zh-hk"]
        ];
    }

    #[Field]
    public function isViewAsMode(#[Autowire] \Light\Framework\Auth\Service $service): bool
    {
        return $service->isViewAsMode();
    }

    #[Field]
    public function hasBioAuth(): bool
    {
        return class_exists(\Light\Auth\WebAuthn\WebAuthnService::class);
    }

    #[Field]
    public function isTwoFactorAuthentication(#[Autowire] LightApp $app): bool
    {
        return $app->isTwoFactorAuthentication();
    }

    #[Field]
    public function isDevMode(#[Autowire] LightApp $app): bool
    {
        return $app->isDevMode();
    }

    #[Field]
    #[Logged]
    /**
     * @return string[]
     */
    public function getPermissions(#[Autowire] LightApp $app): array
    {
        return $app->getPermissions();
    }


    #[Field(outputType: "mixed")]
    #[Logged]
    public function getMenus(#[InjectUser()] User $user, #[Autowire] LightApp $app)
    {
        return $this->filterMenus($app->getMenus(), $app->getRbac(), $user->getRoles());
    }

    private function filterMenus(array $menus, Rbac $rbac, array $roles)
    {
        $result = [];
        foreach ($menus as $menu) {
            if (!$menu["icon"]) {
                $menu["icon"] = "sym_o_circle";
            }

            if ($menu["children"]) {
                $menu["children"] = $this->filterMenus($menu["children"], $rbac, $roles);

                if (!$menu["to"] && empty($menu["children"])) {
                    continue;
                }
            }

            if ($permission = $menu["permission"]) {
                $canAccess = false;

                if (is_string($menu["permission"])) {
                    $permission = [$permission];
                }

                foreach ($permission as $p) {

                    if (substr($p, 0, 1) == "#") {
                        if (in_array(substr($p, 1), $roles)) {
                            $canAccess = true;
                            break;
                        }
                    }


                    foreach ($roles as $role) {
                        if ($rbac->hasRole($role) && $rbac->getRole($role)->can($p)) {
                            $canAccess = true;
                            break;
                        }
                    }
                }

                if ($canAccess) {
                    $result[] = $menu;
                }
            } else {
                $result[] = $menu;
            }
        }

        return $result;
    }

    #[Field]
    function getMicrosoftTenantId(): ?string
    {
        return (new Auth)->getMicrosoftTenantId();
    }

    #[Field]
    function getMicrosoftClientId(): ?string
    {
        return (new Auth)->getMicrosoftClientId();
    }


    #[Field]
    function getFacebookAppId(): ?string
    {
        return (new Auth)->getFacebookAppId();
    }

    #[Field] function getGoogleClientId(): ?string
    {
        return (new Auth)->getGoogleClientId();
    }

    #[Field]
    public function isWebAuthnEnabled(): bool
    {
        return Config::Value("webauthn_enabled", true);
    }


    #[Field]
    public function isNotificationBellEnabled(): bool
    {
        $value = Config::Value("notification_bell_enabled");
        return $value === null || $value === "" || $value === "1" || $value === true;
    }

    #[Field]
    public function isSkipRouteGuardCheck(): bool
    {
        return Config::Value("skip_route_guard_check") === "1";
    }

    #[Field]
    public function isForgetPasswordEnabled(): bool
    {
        return Config::Value("forget_password_enabled", true);
    }

    #[Field]
    public function getCompany(): string
    {
        return Config::Value("company", "HostLink");
    }

    #[Field]
    public function isPasswordBasedEnabled(): bool
    {
        return Config::Value("authentication_password_based", true);
    }

    #[Field]
    public function getCompanyLogo(): ?string
    {
        return Config::Value("company_logo");
    }

    #[Field]
    public function getCopyrightYear(): ?string
    {
        return Config::Value("copyright_year", date("Y"));
    }

    #[Field]
    public function getCopyrightName(): ?string
    {
        return Config::Value("copyright_name", "HostLink(HK)");
    }

    #[Field]
    public function isLogged(#[InjectUser] $user, #[Autowire] Rbac $rbac): bool
    {
        if (!$user) return false;

        $rbacUser = $rbac->getUser($user->user_id);
        if (!$rbacUser) return false;

        return $rbacUser->is("Users") || $rbacUser->is("Administrators") || $rbacUser->is("Powers Users");
    }



    #[Field]
    #[Logged]
    #[Right("config.list")]
    /**
     * @return \Light\Framework\Model\Config[]
     */
    public function getConfig(): array
    {
        return Config::Query()->toArray();
    }

    #[Field]
    #[Logged]
    /**
     * @return mixed
     */
    function getCustomMenus(#[Autowire] LightApp $app): array
    {
        return $app->getCustomMenus();
    }

    #[Field]
    /**
     * @param ?mixed $filters
     * @return \Light\Framework\Model\MailLog[]
     * @deprecated Use mailLogs instead.
     */
    #[Right("mail_log.list")]
    public function listMailLog($filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return $this->getMailLogs($filters, $sort);
    }

    /**
     * @param ?mixed $filters
     * @return \Light\Framework\Model\MailLog[]
     */
    #[Field]
    #[Right("mail_log.list")]
    public function getMailLogs($filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return MailLog::Query()->filters($filters)->sort($sort);
    }

    #[Field]
    /**
     * @param ?mixed $filters
     * @return \Light\Framework\Model\EventLog[]
     * @deprecated Use eventLogs instead.
     */
    #[Right("event_log.list")]
    public function listEventLog($filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return $this->getEventLogs($filters, $sort);
    }

    /**
     * @param ?mixed $filters
     * @return \Light\Framework\Model\EventLog[]
     */
    #[Field]
    #[Right("event_log.list")]
    public function getEventLogs($filters = null, ?string $sort = ''): \Light\Db\Query
    {
        $q = EventLog::Query();

        if (isset($filters["username"]["contains"])) {
            $q = $q->whereRaw("user_id IN (SELECT user_id FROM User WHERE username LIKE ?)", ["%" . $filters["username"]["contains"] . "%"]);
            unset($filters["username"]);
        }

        return $q->filters($filters)->sort($sort);
    }

    #[Field]
    #[Right('config.list')]
    #[Logged]
    /**
     * @return \Light\Framework\Model\Config[]
     * @param ?mixed $filters
     * @deprecated Use configs instead.
     */
    public function listConfig($filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return $this->getConfigs($filters, $sort);
    }

    /**
     * @return \Light\Framework\Model\Config[]
     * @param ?mixed $filters
     */
    #[Field]
    #[Right('config.list')]
    #[Logged]
    public function getConfigs($filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return Config::Query()->filters($filters)->sort($sort);
    }


    #[Field]
    #[Logged]
    /**
     * @return \Light\Framework\Model\User[]
     * @param ?mixed $filters
     * @deprecated Use users instead.
     */
    #[Right("user.list")]
    public function listUser(#[InjectUser] \Light\Framework\Model\User $user, $filters = null, ?string $sort = ""): \Light\Db\Query
    {
        return $this->getUsers($user, $filters, $sort);
    }

    /**
     * @return \Light\Framework\Model\User[]
     * @param ?mixed $filters
     */
    #[Field]
    #[Logged]
    #[Right("user.list")]
    public function getUsers(#[InjectUser] User $user, $filters = null, ?string $sort = ""): \Light\Db\Query
    {
        $query = User::Query()->filters($filters)->sort($sort);
        if (!$user->is("Administrators")) {
            $query = $query->whereRaw("user_id NOT IN (SELECT user_id FROM UserRole WHERE role = 'Administrators')");
        }

        return $query;
    }

    /**
     * Resolve display names without granting access to user management.
     * @param int[] $user_ids
     * @return UserIdentity[]
     */
    #[Field]
    #[Logged]
    public function userIdentities(array $user_ids): array
    {
        $user_ids = array_values(array_unique($user_ids));
        if (!$user_ids) {
            return [];
        }

        $identities = [];
        foreach (User::Query()->where(['user_id' => $user_ids]) as $user) {
            $identities[] = new UserIdentity((int) $user->user_id, $user->getName());
        }
        return $identities;
    }



    #[Field]
    #[Logged]
    /**
     * @return \Light\Framework\Model\Role[]
     */
    #[Right("role.list")]
    public function getRoles(#[Autowire] Rbac $rbac, #[InjectUser] \Light\Framework\Model\User $user): array
    {
        $rs = [];
        foreach ($rbac->getRoles() as $role) {

            //only administrators can see administrators
            if ($role->getName() == "Administrators" && !$user->is("Administrators")) continue;

            //only administrators can see Everyone
            if ($role->getName() == "Everyone" && !$user->is("Administrators")) continue;

            $rs[] = Role::LoadByRole($role);
        }

        return $rs;
    }

    /** @deprecated Use fileSystems instead. */
    #[Field(outputType: "mixed")]
    #[Right("filesystem.list")]
    public function listFileSystem(): array
    {
        return $this->getFileSystems();
    }

    #[Field(outputType: "mixed")]
    #[Right("filesystem.list")]
    public function getFileSystems(): array
    {
        if (!$config = Config::Get(["name" => "fs"])) {
            return [];
        }
        return json_decode($config->value);
    }

    #[Field]
    #[Logged]
    /**
     * @return \Light\Framework\Model\SystemValue[]
     * @param ?mixed $filters
     * @deprecated Use systemValues instead.
     */
    #[Right('system_value.list')]
    public function listSystemValue($filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return $this->getSystemValues($filters, $sort);
    }

    /**
     * @return \Light\Framework\Model\SystemValue[]
     * @param ?mixed $filters
     */
    #[Field]
    #[Logged]
    #[Right('system_value.list')]
    public function getSystemValues($filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return SystemValue::Query()->filters($filters)->sort($sort);
    }

    #[Field]
    #[Logged]
    /**
     * @return \Light\Framework\Model\UserLog[]
     * @param ?mixed $filters
     * @deprecated Use userLogs instead.
     */
    #[Right("user_log.list")]
    public function listUserLog(#[InjectUser] User $user, $filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return $this->getUserLogs($user, $filters, $sort);
    }

    /**
     * @return \Light\Framework\Model\UserLog[]
     * @param ?mixed $filters
     */
    #[Field]
    #[Logged]
    #[Right("user_log.list")]
    public function getUserLogs(#[InjectUser] User $user, $filters = null, ?string $sort = ''): \Light\Db\Query
    {
        return UserLog::visibleTo($user, $filters, $sort);
    }

    #[Field]
    #[Right("permission.list")]
    /**
     * @param ?mixed $filters
     * @return \Light\Framework\Model\Permission[]
     */
    public function listPermission($filters = null,  ?string $sort = ''): \Light\Db\Query
    {
        return Permission::Query()->filters($filters)->sort($sort);
    }
}
