<?php

namespace App\Actions\Auth;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;
use LogicException;

final class CreateLearner implements CreatesNewUsers
{
    /** @param array<string, mixed> $input */
    public function create(array $input): User
    {
        $values = Validator::make($input, [
            'name' => ['required', 'string', 'max:120', 'not_regex:/[<>\x00-\x1F\x7F]/'],
            'email' => ['required', 'string', 'ascii', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'min:12', 'max:128', 'confirmed'],
            'id' => ['missing'],
            'role' => ['missing'],
            'roles' => ['missing'],
            'permissions' => ['missing'],
            'status' => ['missing'],
            'email_verified_at' => ['missing'],
            'remember' => ['missing'],
        ])->validate();

        $email = Str::lower(trim($values['email']));
        $hash = Hash::make($values['password']);

        try {
            return DB::transaction(function () use ($values, $email, $hash): User {
                $roleId = DB::table('biophlo.roles')->where('key', 'learner')->value('id');
                if (! is_string($roleId)) {
                    throw new LogicException('Learner role has not been provisioned.');
                }

                $user = new User;
                $user->forceFill(['name' => trim($values['name']), 'email' => $email, 'password' => $hash])->save();
                DB::table('biophlo.user_roles')->insert(['user_id' => $user->id, 'role_id' => $roleId]);

                return $user;
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['email' => 'This email cannot be used to register.']);
        }
    }
}
