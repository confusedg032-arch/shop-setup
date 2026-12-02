<?php
declare(strict_types=1);

namespace App\Auth;

final class UsersController
{
    public static function index(array $params, array $auth): void
    {
        [$page, $per] = Http::paging();
        $q = isset($_GET['q']) && is_string($_GET['q']) ? trim($_GET['q']) : '';
        $sort = $_GET['sort'] ?? 'created';
        $dir = $_GET['dir'] ?? 'asc';
        $fields = [];
        if (!is_string($sort) || !isset(Users::SORTS[$sort])) {
            $fields['sort'] = 'Sort by one of: ' . implode(', ', array_keys(Users::SORTS)) . '.';
        }
        if (!is_string($dir) || !in_array($dir, ['asc', 'desc'], true)) {
            $fields['dir'] = 'Use asc or desc.';
        }
        if ($fields) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', $fields);
        }
        [$items, $total] = Users::page($page, $per, $q, $sort, $dir);
        Http::ok(['items' => array_values($items), 'pagination' => ['page' => $page, 'per_page' => $per, 'total' => $total, 'total_pages' => (int) ceil($total / max(1, $per))]]);
    }

    public static function create(array $params, array $auth): void
    {
        $body = Http::body();
        $name = Http::str($body, 'name');
        $email = Users::normalizeEmail(Http::str($body, 'email'));
        $role = Http::str($body, 'role');
        $temp = Http::str($body, 'temporary_password', false);

        $fields = [];
        if ($name === '' || mb_strlen($name) > 100) {
            $fields['name'] = 'Enter a name of up to 100 characters.';
        }
        if (!Users::validEmail($email)) {
            $fields['email'] = 'Enter a valid email address.';
        }
        if (!in_array($role, Users::ROLES, true)) {
            $fields['role'] = 'Choose owner or staff.';
        }
        if (($e = Passwords::validate($temp, $email)) !== null) {
            $fields['temporary_password'] = $e;
        }
        if ($fields) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', $fields);
        }
        try {
            $id = Users::insert($name, $email, $temp, $role, true);
        } catch (\PDOException $e) {
            if (Users::isDuplicateKey($e)) {
                Http::fail(422, 'validation_failed', 'That email is already used.', ['email' => 'Another account already uses this email.']);
            }
            throw $e;
        }
        Audit::log(Audit::USER_CREATED, $auth['user']['id'], 'id ' . $id . ' role ' . $role);
        Http::ok(Users::view(Users::findById($id)), 201);
    }

    public static function update(array $params, array $auth): void
    {
        $id = self::id($params);
        $body = Http::body();
        $changes = [];
        $fields = [];
        if (array_key_exists('name', $body)) {
            $name = Http::str($body, 'name');
            if ($name === '' || mb_strlen($name) > 100) {
                $fields['name'] = 'Enter a name of up to 100 characters.';
            } else {
                $changes['name'] = $name;
            }
        }
        if (array_key_exists('role', $body)) {
            $role = Http::str($body, 'role');
            if (!in_array($role, Users::ROLES, true)) {
                $fields['role'] = 'Choose owner or staff.';
            } else {
                $changes['role'] = $role;
            }
        }
        if (array_key_exists('is_active', $body)) {
            if (!is_bool($body['is_active'])) {
                $fields['is_active'] = 'Send true or false.';
            } else {
                $changes['is_active'] = $body['is_active'];
            }
        }
        if (!$fields && !$changes) {
            $fields['name'] = 'Send at least one of name, role or is_active.';
        }
        if ($fields) {
            Http::fail(422, 'validation_failed', 'Please fix the highlighted fields.', $fields);
        }

        $before = Users::findById($id);
        [$row, $err] = Users::update($id, (int) $auth['user']['id'], $changes);
        if ($err === 'not_found') {
            Http::fail(404, 'not_found', 'That user does not exist.');
        }
        if ($err === 'self_deactivate') {
            Http::fail(409, 'cannot_deactivate_self', 'You cannot deactivate your own account.');
        }
        if ($err === 'last_owner') {
            Http::fail(409, 'last_owner', 'This is the last active owner. Make another owner first.');
        }
        Audit::log(Audit::USER_CHANGED, $auth['user']['id'], 'id ' . $id . ' fields ' . implode(',', array_keys($changes)));
        if ($before !== null && (int) $before['is_active'] === 1 && (int) $row['is_active'] === 0) {
            Audit::log(Audit::USER_DEACTIVATED, $auth['user']['id'], 'id ' . $id);
        }
        Http::ok(Users::view($row));
    }

    public static function resetPassword(array $params, array $auth): void
    {
        $id = self::id($params);
        $body = Http::body();
        $temp = Http::str($body, 'temporary_password', false);
        $target = Users::findById($id);
        if ($target === null) {
            Http::fail(404, 'not_found', 'That user does not exist.');
        }
        if ($id === (int) $auth['user']['id']) {
            Http::fail(409, 'use_change_password', 'To change your own password, use the change password form.');
        }
        if (($e = Passwords::validate($temp, (string) $target['email'])) !== null) {
            Http::fail(422, 'validation_failed', 'The temporary password was not accepted.', ['temporary_password' => $e]);
        }
        Users::setPassword($id, $temp, true);
        Audit::log(Audit::PASSWORD_RESET, $auth['user']['id'], 'id ' . $id);
        Http::ok(['reset' => true]);
    }

    private static function id(array $params): int
    {
        $raw = (string) ($params['id'] ?? '');
        if (!ctype_digit($raw) || $raw === '0') {
            Http::fail(404, 'not_found', 'That user does not exist.');
        }
        return (int) $raw;
    }
}
