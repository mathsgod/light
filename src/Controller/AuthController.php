<?php

namespace Light\Framework\Controller;

use GraphQL\Error\Error;
use Ramsey\Uuid\Uuid;

use Light\Framework\App;
use Light\Framework\Auth\Service;
use Light\Framework\Auth\TokenManager;
use Light\Framework\Input\User as InputUser;
use Light\Framework\Model\APIKey;
use Light\Framework\Model\Config;
use Light\Framework\Type\System;
use Light\Framework\Model\User;
use Light\Framework\Model\UserLog;
use TheCodingMachine\GraphQLite\Annotations\Autowire;
use TheCodingMachine\GraphQLite\Annotations\InjectUser;
use TheCodingMachine\GraphQLite\Annotations\Logged;
use TheCodingMachine\GraphQLite\Annotations\Mutation;
use TheCodingMachine\GraphQLite\Annotations\Query;
use TheCodingMachine\GraphQLite\Annotations\Right;
use TheCodingMachine\GraphQLite\Annotations\UseInputType;

class AuthController
{
    #[Mutation]
    public function updateTwoFactorAuthentication(string $username, string $password, string $secret, string $code, #[Autowire] App $app): bool
    {
        $auth = $app->getAuthentication();
        $user = $auth->authorizeSetupWithPassword($username, $password);
        if (!$user) throw new Error("update two factor authentication failed");
        if (!$auth->confirmTotp($user, $secret, $code)) throw new Error("setup two factor authentication failed");
        return true;
    }

    #[Mutation]
    public function changeExpiredPassword(string $username, string $old_password, string $new_password): bool
    {

        $user = User::Get(["username" => $username]);
        if (!$user) {
            // Dummy password_verify to keep response time constant
            password_verify($old_password, "$2y$10$" . str_repeat("0", 53));
            throw new Error("User not found");
        }

        if ($user->status != 0) {
            throw new Error("User not found");
        }

        //check password is expired ?
        if (!Config::Value("password_expiration")) {
            throw new Error("Password expiration is not enabled");
        }

        //check duration of password
        $duration = Config::Value("password_expiration_duration", 90); //90 days
        $diff = strtotime(date("Y-m-d")) - strtotime($user->password_dt ?: "1970-01-01");
        if ($diff < $duration * 24 * 60 * 60) {
            throw new Error("Password is not expired");
        }

        if (!self::PasswordVerify($old_password, $user->password)) {
            throw new Error("Old password is not correct");
        }

        if ($user->secret) {
            // 2FA-protected accounts must use the regular reset flow
            throw new Error("Old password is not correct");
        }

        $system = new System();
        if (!$system->isValidPassword($new_password)) {
            throw new Error("Password is not valid to the password policy");
        }


        User::Query([
            "user_id" => $user->user_id
        ])->update([
            "password" => password_hash($new_password, PASSWORD_DEFAULT),
            "password_dt" => date("Y-m-d H:i:s")
        ]);

        return true;
    }


    #[Mutation]
    #[Logged]
    #[Right('user.reset2fa')]
    public function reset2FA(int $id): bool
    {
        $user = User::Get($id);
        if (!$user) {
            throw new Error("User not found");
        }

        $user->secret = "";
        $user->save();
        return true;
    }


    #[Mutation(name: "lightAuthRegisterFacebook")]
    #[Logged]
    public function registerFacebook(string $access_token, #[InjectUser] User $user): bool
    {
        $client = new \GuzzleHttp\Client([
            "verify" => false
        ]);

        $response = $client->get("https://graph.facebook.com/me?fields=id,name,email", [
            "headers" => [
                "Authorization" => "Bearer " . $access_token
            ]
        ]);

        $body = json_decode($response->getBody()->getContents(), true);

        //reset all facebook
        foreach (User::Query(["facebook" => $body["id"]]) as $u) {
            $u->facebook = "";
            $u->save();
        }

        if ($id = $body["id"]) {
            $user->facebook = $id;
            $user->save();
            return true;
        }

        throw new Error("Facebook login error");
    }

    #[Mutation(name: "lightAuthUnlinkFacebook")]
    #[Logged]
    public function unlinkFacebook(#[InjectUser] User $user): bool
    {
        if ($user->facebook) {
            $user->facebook = "";
            $user->save();
        }
        return true;
    }

    #[Mutation(name: "lightAuthUnlinkMicrosoft")]
    #[Logged]
    public function unlinkMicrosoft(#[InjectUser] User $user): bool
    {
        if ($user->microsoft) {
            $user->microsoft = "";
            $user->save();
        }
        return true;
    }

    #[Mutation(name: "lightAuthUnlinkGoogle")]
    #[Logged]
    public function unlinkGoogle(#[InjectUser] User $user): bool
    {
        if ($user->google) {
            $user->google = "";
            $user->save();
        }
        return true;
    }



    //microsoft register
    #[Mutation(name: "lightAuthRegisterMicrosoft")]
    #[Logged]
    function registerMicrosoft(string $account_id, #[InjectUser] User $user): bool
    {
        //reset all microsoft
        foreach (User::Query(["microsoft" => $account_id]) as $u) {
            $u->microsoft = "";
            $u->save();
        }

        $user->microsoft = $account_id;
        $user->save();
        return true;
    }

    //google register
    #[Mutation(name: "lightAuthRegisterGoogle")]
    #[Logged]
    function registerGoogle(string $credential, #[InjectUser] User $user): bool
    {
        if (!\Composer\InstalledVersions::isInstalled("google/apiclient")) {
            throw new Error("google/apiclient is not installed");
        }

        if (!$google_client_id = Config::Value("authentication_google_client_id")) {
            throw new Error("GOOGLE_CLIENT_ID is not set");
        }

        $client = new \Google_Client(["client_id" => $google_client_id]);
        $client->setHttpClient(new \GuzzleHttp\Client(["verify" => false]));
        $payload = $client->verifyIdToken($credential);

        if (!$payload) {
            throw new Error("Google login error");
        }

        // Reset any existing link for this Google account.
        foreach (User::Query(["google" => $payload["sub"]]) as $u) {
            $u->google = "";
            $u->save();
        }

        $user->google = $payload["sub"];
        $user->save();

        return true;
    }

    //microsoft login
    #[Mutation(name: "lightAuthLoginMicrosoft")]
    function loginMicrosoft(string $access_token, #[Autowire] App $app): bool
    {
        if (!Config::Value("authentication_microsoft_client_id")) {
            throw new Error("Microsoft client id is not set");
        }

        $client = new \GuzzleHttp\Client([
            "verify" => false
        ]);

        $response = $client->get("https://graph.microsoft.com/v1.0/me", [
            "headers" => [
                "Authorization" => "Bearer " . $access_token
            ]
        ]);

        $body = json_decode($response->getBody()->getContents(), true);

        if ($id = $body["id"]) {
            $user = User::Get(["microsoft" => $id, "status" => 0]);
            if (!$user) {
                throw new Error("Microsoft login error");
            }

            $app->userLogin($user);
            return true;
        }

        throw new Error("Microsoft login error");
    }

    //facebook login
    #[Mutation(name: "lightAuthLoginFacebook")]
    public function loginFacebook(string $access_token, #[Autowire] App $app): bool
    {
        if (!Config::Value("authentication_facebook_app_id")) {
            throw new Error("Facebook app id is not set");
        }

        $client = new \GuzzleHttp\Client([
            "verify" => false
        ]);

        $response = $client->get("https://graph.facebook.com/me?fields=id,name,email", [
            "headers" => [
                "Authorization" => "Bearer " . $access_token
            ]
        ]);

        $body = json_decode($response->getBody()->getContents(), true);

        if ($id = $body["id"]) {
            $user = User::Get(["facebook" => $id, "status" => 0]);
            if (!$user) {
                throw new Error("Facebook login error");
            }

            $app->userLogin($user);
            return true;
        }

        throw new Error("Facebook login error");
    }

    // google login
    #[Mutation(name: "lightAuthLoginGoogle")]
    function loginGoogle(string $credential, #[Autowire] App $app): bool
    {
        if (!\Composer\InstalledVersions::isInstalled("google/apiclient")) {
            throw new Error("google/apiclient is not installed");
        }

        if (!$google_client_id = Config::Value("authentication_google_client_id")) {
            throw new Error("google client id is not set");
        }

        $client = new \Google_Client(["client_id" => $google_client_id]);
        $client->setHttpClient(new \GuzzleHttp\Client(["verify" => false]));
        $payload = $client->verifyIdToken($credential);

        if (!$payload) {
            throw new Error("Google login error");
        }

        $user = User::Get(["google" => $payload["sub"], "status" => 0]);
        if (!$user) {
            throw new Error("Google login error");
        }

        $app->userLogin($user);

        return true;
    }




    #[Mutation]
    public function logout(#[Autowire] Service $service, #[Autowire] App $app, #[Autowire] \Psr\Http\Message\ServerRequestInterface $request): bool
    {
        $refresh_token_expire = $app->getRefreshTokenExpire();
        $cache = $app->getCache();
        $jti = $service->getJti();
        $session_id = $service->getSessionId();

        if ($jti) {
            $cache->set("revoked_token_" . $jti, true, $refresh_token_expire);
        }
        if ($session_id) {
            $cache->set(Service::REVOKED_SESSION_PREFIX . $session_id, true, $refresh_token_expire);
        }

        // Also revoke the refresh token from the cookie so the session is fully terminated
        $cookies = $request->getCookieParams();
        if (!empty($cookies["refresh_token"])) {
            try {
                $refresh_payload = TokenManager::decode($cookies["refresh_token"]);
                if (($refresh_payload->type ?? null) === "refresh_token" && !empty($refresh_payload->jti)) {
                    $cache->set("revoked_refresh_token_" . $refresh_payload->jti, true, $refresh_token_expire);
                }
            } catch (\Exception $e) {
                // ignore: refresh token may be expired or malformed
            }
        }


        if ($session_id) {
            UserLog::Query([
                "jti" => $session_id
            ])->update([
                "logout_dt" => date("Y-m-d H:i:s")
            ]);
        }

        $app->getAuthentication($request)->rotateBrowserBinding();

        //set cookie
        setcookie("access_token", "", [
            "expires" => time() - 3600,
            "path" => "/",
            "domain" => $_ENV["COOKIE_DOMAIN"] ?? "",
            "secure" => $_ENV["COOKIE_SECURE"] ?? false,
            "httponly" => true,
            "samesite" => $_ENV["COOKIE_SAMESITE"] ?? "Lax"
        ]);

        //set cookie
        setcookie("refresh_token", "", [
            "expires" => time() - 3600,
            "path" => $app->getRefreshTokenCookiePath(),
            "domain" => $_ENV["COOKIE_DOMAIN"] ?? "",
            "secure" => $_ENV["COOKIE_SECURE"] ?? false,
            "httponly" => true,
            "samesite" => $_ENV["COOKIE_SAMESITE"] ?? "Lax"
        ]);

        return true;
    }


    #[Mutation]
    public function login(#[Autowire] App $app, string $username, string $password, ?string $code = null): bool
    {
        return $app->getAuthentication()->login($username, $password, $code);
    }

    private static function PasswordVerify(string $password, string $hash)
    {
        $p = substr($hash, 0, 2);
        if ($p == '$5' || $p == '$6') {
            throw new Error("Password is created with old system, please contact your administrator to reset your password");
        }
        return password_verify($password, $hash);
    }


    #[Query]
    public function getMy(#[InjectUser] ?User $user): ?User
    {
        return $user;
    }

    #[Mutation]
    #[Logged]
    public function updateMy(#[InjectUser] User $user, #[UseInputType(inputType: "UpdateMyInput")] InputUser $data): bool
    {
        $user->bind($data);
        $user->save();
        return true;
    }



    /**
     * Updates the two-factor authentication secret for the authenticated user.
     */
    #[Mutation]
    #[Logged]
    public function updateMy2FA(#[InjectUser] User $user, string $secret, string $code, #[Autowire] App $app): bool
    {
        if ($user->isTwoFactorEnabled()) throw new Error("Two-factor authentication is already enabled");
        if (!$app->getAuthentication()->confirmTotp($user, $secret, $code, reportStaleSetup: true)) {
            throw new Error('Two-factor verification failed. Try a fresh code. If it still fails, restart setup.');
        }
        return true;
    }

    /** @return mixed */
    #[Mutation]
    #[Logged]
    public function beginMy2FAReplacement(
        #[InjectUser] User $user,
        #[\SensitiveParameter] string $password,
        #[\SensitiveParameter] string $code,
        #[Autowire] App $app
    ): mixed {
        return $app->getAuthentication()->beginTotpReplacement($user, $password, $code);
    }

    #[Mutation]
    #[Logged]
    public function confirmMy2FAReplacement(
        #[InjectUser] User $user,
        #[\SensitiveParameter] string $setupToken,
        #[\SensitiveParameter] string $code,
        #[Autowire] App $app
    ): bool {
        if (!$app->getAuthentication()->confirmTotpReplacement($user, $setupToken, $code)) {
            throw new Error('Two-factor verification failed. Try a fresh code or restart setup.');
        }

        return true;
    }

    /**
     * Disables two-factor authentication for the authenticated user after
     * re-verifying both their password and current authenticator code.
     */
    #[Mutation]
    #[Logged]
    public function disableMy2FA(
        #[InjectUser] User $user,
        string $password,
        string $code,
        #[Autowire] App $app
    ): bool {
        if ($app->isTwoFactorAuthentication()) throw new Error("Two-factor authentication is required by the system");
        if (!$app->getAuthentication()->disableTotp($user, $password, $code)) {
            throw new Error("Password or two-factor authentication code is incorrect");
        }
        return true;
    }


    #[Mutation]
    /**
     * @return mixed
     */
    #[Logged]
    public function getMy2FA(#[InjectUser] User $user, #[Autowire] App $app)
    {
        return $app->getAuthentication()->beginTotp($user);
    }

    #[Mutation]
    #[Logged]
    public function markNotificationRead(#[InjectUser] User $user, int $id): bool
    {
        if ($n = \Light\Framework\Model\Notification::Get(['notification_id' => $id, 'user_id' => $user->user_id])) {
            $n->is_read = 1;
            $n->save();
            return true;
        }
        return false;
    }

    #[Mutation]
    #[Logged]
    public function markAllNotificationsRead(#[InjectUser] User $user): bool
    {
        \Light\Framework\Model\Notification::Query(['user_id' => $user->user_id, 'is_read' => 0])->update(['is_read' => 1]);
        return true;
    }

    #[Mutation]
    #[Logged]
    public function deleteNotification(#[InjectUser] User $user, int $id): bool
    {
        if ($n = \Light\Framework\Model\Notification::Get(['notification_id' => $id, 'user_id' => $user->user_id])) {
            $n->delete();
            return true;
        }
        return false;
    }

    #[Mutation]
    #[Logged]
    /**
     * @param int[] $ids
     */
    public function deleteNotifications(#[InjectUser] User $user, array $ids): bool
    {
        foreach ($ids as $id) {
            if ($n = \Light\Framework\Model\Notification::Get(['notification_id' => $id, 'user_id' => $user->user_id])) {
                $n->delete();
            }
        }
        return true;
    }

    #[Mutation]
    #[Logged]
    #[Right("notification.send")]
    public function sendNotification(int $user_id, string $type, string $title, string $message, ?string $link = null): bool
    {
        \Light\Framework\Model::Notify($user_id, $type, $title, $message, $link);
        return true;
    }

    #[Mutation]
    public function forgetPasswordVerifyCode(#[Autowire] App $app, string $jwt, string $code): bool
    {
        try {
            $payload = TokenManager::decode($jwt);
        } catch (\Exception $e) {
            return false;
        }

        // 限制每個 code 最多 5 次驗證
        $cacheKey = 'reset_code_attempt_' . $payload->code_hash;
        $cache = $app->getCache();

        $attempts = $cache->get($cacheKey) ?? 0;
        if ($attempts >= 5) {
            return false; // 超過次數
        }
        $cache->set($cacheKey, $attempts + 1, 600); // 10分鐘過期

        return ($payload->code_hash == hash('sha256', $code . TokenManager::applicationSecret()));
    }

    #[Mutation]
    public function resetPassword(#[Autowire] App $app, string $jwt,  string $password, string $code): bool
    {
        try {
            $payload = TokenManager::decode($jwt);
        } catch (\Exception $e) {
            throw new Error("Code is expired or not valid");
        }

        //verify code
        if (($payload->type ?? null) != "reset_password") {
            throw new Error("Code is expired or not valid");
        }

        if ($this->forgetPasswordVerifyCode($app, $jwt, $code) == false) {
            throw new Error("Code is expired or not valid");
        }


        $user = User::Get($payload->user_id);
        if (!$user) {
            throw new Error("User not found");
        }

        if ($payload->code_hash != hash('sha256', $code . TokenManager::applicationSecret())) {
            throw new Error("Code is expired or not valid");
        }

        $system = new System();
        if (!$system->isValidPassword($password)) {
            throw new Error("Password is not valid to the password policy");
        }

        User::Query([
            "user_id" => $user->user_id
        ])->update([
            "password" => password_hash($password, PASSWORD_DEFAULT),
            "password_dt" => date("Y-m-d H:i:s"),
        ]);

        return true;
    }

    #[Mutation]
    #[Logged]
    public function createAccessToken(
        #[InjectUser] User $user,
        string $name,
        ?int $expired_time = 0
    ): string {
        $jti = Uuid::uuid4()->toString();

        $payload = [
            "iss" => "light server",
            "jti" => $jti,
            "iat" => time(),
            "id"  => $user->user_id,
            "role" => "Users",
            "name" => $name,
            "type" => "access_token"
        ];

        if ($expired_time > 0) {
            $payload["exp"] = time() + $expired_time;
        }

        $token = TokenManager::encode($payload);

        \Light\Framework\Database\Sql::insert('APIKey', [
            "name"         => $name,
            "key"          => $token,
            "user_id"      => $user->user_id,
            "created_time" => date("Y-m-d H:i:s")
        ]);

        return $token;
    }

    #[Mutation]
    #[Logged]
    public function createAudienceAccessToken(
        string $audience,
        #[InjectUser] User $user,
        #[Autowire] App $app,
        #[Autowire] Service $service,
    ): string {
        if (empty($_ENV['JWT_AUDIENCE'])) {
            throw new Error('JWT_AUDIENCE must be configured before issuing audience tokens');
        }

        $rbacUser = $app->getRbac()->getUser((string) $user->user_id);
        if ($rbacUser === null) {
            $rbacUser = $app->getRbac()->addUser((string) $user->user_id, $user->getRoles());
        }

        try {
            $permissions = $app->getAudienceRegistry()->filterPermissions(
                $audience,
                $rbacUser->getPermissions(),
            );
        } catch (\InvalidArgumentException) {
            throw new Error('Unknown audience');
        }

        $payload = [
            'aud' => $audience,
            'client_id' => $_ENV['JWT_CLIENT_ID'] ?? 'hostlink-app',
            'jti' => Uuid::uuid4()->toString(),
            'iat' => time(),
            'exp' => time() + $app->getAccessTokenExpire(),
            'id' => $user->user_id,
            'roles' => $user->getRoles(),
            'permissions' => $permissions,
            'type' => 'access_token',
        ];
        if ($sessionId = $service->getSessionId()) {
            $payload['sid'] = $sessionId;
        }

        return TokenManager::encode($payload, ['typ' => 'at+jwt']);
    }

    #[Mutation]
    public function forgetPassword(#[Autowire] App $app, string $username, string $email): string
    {
        $cache = $app->getCache();
        $ip = $_SERVER["REMOTE_ADDR"] ?? "unknown";

        // Rate limit by IP — prevents email bombing
        $ip_key = "forget_password_ip_" . hash('sha256', $ip);
        $ip_attempts = $cache->get($ip_key, 0);
        if ($ip_attempts >= 10) {
            // Return silent success to avoid revealing rate limit state
            return "";
        }

        // Rate limit by email target — prevents targeted attacks
        $email_key = "forget_password_email_" . hash('sha256', $email);
        $email_attempts = $cache->get($email_key, 0);
        if ($email_attempts >= 3) {
            // Return silent success without sending email
            return "";
        }

        if (!$user = User::Get([
            "username" => $username,
            "email" => $email
        ])) {
            $cache->set($ip_key, $ip_attempts + 1, 3600);
            return "";
        }

        $cache->set($ip_key, $ip_attempts + 1, 3600);
        $cache->set($email_key, $email_attempts + 1, 3600);

        $code = random_int(100000, 999999);

        // send email
        $mailer = $app->getMailer();
        $mailer->addAddress($email);
        $mailer->Subject = Config::Value("forget_password_email_subject", "Password Reset Code");
        $template = Config::Value("forget_password_email_template", "Your password reset code is: {code}");
        $mailer->msgHTML(str_replace("{code}", $code, $template));
        try {
            $mailer->send();
        } catch (\Exception $e) {
            throw new Error($e->getMessage());
        }

        // hash code
        $code_hash = hash('sha256', $code . TokenManager::applicationSecret());

        // 產生 JWT
        $payload = [
            'user_id' => $user->user_id,
            'code_hash' => $code_hash,
            'exp' => time() + 600, // 10分鐘
            'iat' => time(), // JWT 發行時間
            'type' => 'reset_password'
        ];
        $jwt = TokenManager::encode($payload);

        // 前端收到 jwt，之後 resetPassword/verifyCode 時一齊傳返 server
        return $jwt;
    }
}
