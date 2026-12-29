<?php

/*
Pterodactyl®
Copyright © Dane Everitt <dane@daneeveritt.com> and contributors

Permission is hereby granted, free of charge, to any person obtaining a copy
of this software and associated documentation files (the "Software"), to deal
in the Software without restriction, including without limitation the rights
to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
copies of the Software, and to permit persons to whom the Software is
furnished to do so, subject to the following conditions:

The above copyright notice and this permission notice shall be included in all
copies or substantial portions of the Software.

THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
SOFTWARE.
*/

namespace App\Console\Commands\User;

use App\Exceptions\Model\DataValidationException;
use App\Models\User;
use App\Rules\NoBidiControls;
use App\Rules\PasswordPolicy;
use App\Support\TemporaryPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

class MakeUserCommand extends Command
{
    protected $description = 'Creates a user on the system via the CLI.';

    protected $signature = 'users:create
        {--email= : Email address}
        {--name= : Name}
        {--password= : Password. Without it, one is made up and printed}
        {--admin= : Whether the user is an administrator (true/false)}';

    /**
     * Handle command request to create a new user.
     */
    public function handle(): int
    {
        // Without a terminal the prompts can't ask, and an unanswered prompt
        // either fails with a bare "Required." or, for the admin question,
        // takes its default.
        if (! $this->canPrompt() && ($missing = $this->missingOptions()) !== []) {
            $this->components->error(sprintf(
                'There\'s no terminal to ask in, so pass %s, or run this in a terminal.',
                Arr::join(array_map(fn (string $option): string => "--{$option}", $missing), ', ', ' and '),
            ));

            return self::FAILURE;
        }

        $admin = $this->option('admin');
        $isRootAdmin = $admin === null ? null : filter_var($admin, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($admin !== null && ($admin === '' || $isRootAdmin === null)) {
            $this->components->error('The --admin option must be a boolean value: true, false, 1, or 0.');

            return self::FAILURE;
        }

        $data = [
            'email' => $this->option('email') ?? text(
                label: 'Email Address',
                required: true,
                validate: fn (string $value): ?string => $this->validationError('email', mb_strtolower(trim($value))),
            ),
            'name' => $this->option('name') ?? text(
                label: 'Name',
                required: true,
                validate: fn (string $value): ?string => $this->validationError('name', $value),
            ),
            'password' => $this->option('password') ?? $this->askForPassword(),
        ];

        $generated = $data['password'] === null;
        $data['password'] ??= TemporaryPassword::generate();

        $data['is_root_admin'] = $isRootAdmin ?? confirm('Is this user an administrator?', default: false);

        // Lowercased before the unique check, which compares the stored, lowercase address.
        $data['email'] = mb_strtolower(trim($data['email']));

        $validator = Validator::make($data, $this->rules());

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        try {
            $user = User::create([
                'name' => $data['name'],
                'email' => $data['email'],
                'is_root_admin' => $data['is_root_admin'],
                'password' => $data['password'],
            ]);
        } catch (DataValidationException $exception) {
            foreach ($exception->getMessageBag()->all() as $error) {
                $this->components->error($error);
            }

            return self::FAILURE;
        }

        $this->table(['Field', 'Value'], [
            ['Internal ID', $user->id],
            ['Email', $user->email],
            ['Name', $user->name],
            ['Admin', $user->is_root_admin ? 'Yes' : 'No'],
            ...($generated ? [['Password', $data['password']]] : []),
        ]);

        return self::SUCCESS;
    }

    /** The password typed twice, or null to have one made up. */
    private function askForPassword(): ?string
    {
        if (! $this->canPrompt()) {
            return null;
        }

        $password = password(
            label: 'Password',
            placeholder: 'Leave it empty to have one made up',
            validate: fn (string $value): ?string => $value === '' ? null : $this->validationError('password', $value),
        );

        if ($password === '') {
            return null;
        }

        password(
            label: 'The same password again',
            validate: fn (string $value): ?string => $value === $password ? null : 'That isn\'t the same password.',
        );

        return $password;
    }

    /**
     * Whether the prompts can ask. Input is only non-interactive with
     * --no-interaction, but `docker compose exec -T` gives the command no
     * terminal either, and then the prompts don't ask: Laravel sets them up by
     * the same rule. Tests answer prompts without a terminal.
     */
    private function canPrompt(): bool
    {
        return $this->input->isInteractive()
            && ($this->laravel->runningUnitTests() || (defined('STDIN') && stream_isatty(STDIN)));
    }

    /**
     * The options a run without a terminal leaves unanswered.
     *
     * @return list<string>
     */
    private function missingOptions(): array
    {
        return array_values(array_filter(
            ['email', 'name', 'admin'],
            fn (string $option): bool => $this->option($option) === null,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function rules(): array
    {
        $rules = User::getRules();

        return [
            'email' => $rules['email'],
            'name' => [...$rules['name'], new NoBidiControls],
            'password' => ['required', ...PasswordPolicy::rules()],
            'is_root_admin' => $rules['is_root_admin'],
        ];
    }

    private function validationError(string $field, string $value): ?string
    {
        $validator = Validator::make([$field => $value], [$field => $this->rules()[$field]]);

        return $validator->errors()->first($field) ?: null;
    }
}
