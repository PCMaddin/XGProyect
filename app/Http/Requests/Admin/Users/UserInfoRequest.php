<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Users;

use App\Core\Enumerators\PlanetTypesEnumerator;
use App\Support\Html;
use App\Models\User;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;
use Illuminate\Validation\ValidationException;

class UserInfoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->route('user');
        $userId = $user->id;

        return [
            'username' => [
                'required',
                'string',
                'min:3',
                'max:64',
                'not_regex:' . Html::UNSAFE_IN_NAMES,
                Rule::unique('users', 'name')->ignore($userId, 'id'),
            ],
            'email' => [
                'required',
                'email',
                'max:255',
                Rule::unique('users', 'email')->ignore($userId, 'id'),
            ],
            'password' => ['nullable', 'string', 'min:8'],
            'authlevel' => ['required', 'integer', 'min:0', 'max:3'],
            'home_planet_id' => ['required', 'integer', 'min:1', self::placeOf($user)->where('planet_type', PlanetTypesEnumerator::PLANET)],
            'current_planet' => ['required', 'integer', 'min:1', self::placeOf($user)],
            'ally_id' => ['required', 'integer', 'min:0', Rule::when($this->integer('ally_id') !== 0, ['exists:alliance,alliance_id'])],
        ];
    }

    /**
     * A planet or moon of the player: with another player's as home planet,
     * the player would play that one.
     *
     * @SuppressWarnings("PHPMD.StaticAccess")
     */
    private static function placeOf(User $user): Exists
    {
        return Rule::exists('planets', 'planet_id')->where('planet_user_id', $user->id)->where('planet_destroyed', 0);
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'username' => (string) __('admin/users.us_user_information_username'),
            'email' => (string) __('admin/users.us_user_information_email'),
            'authlevel' => (string) __('admin/users.us_user_information_level'),
            'home_planet_id' => (string) __('admin/users.us_user_information_pp'),
            'current_planet' => (string) __('admin/users.us_user_information_ap'),
        ];
    }

    protected function failedValidation(Validator $validator): void
    {
        /** @var User $user */
        $user = $this->route('user');

        /** @var array<string, mixed> $input */
        $input = $this->input();
        session()->flashInput($input);

        throw ValidationException::withMessages($validator->errors()->toArray())
            ->redirectTo(route('admin.users.info', $user->id));
    }
}
