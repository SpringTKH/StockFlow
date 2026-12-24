<?php

namespace App\Console\Commands;

use App\Exceptions\FirstAdminAlreadyExistsException;
use App\Services\FirstAdminProvisioningService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use LogicException;

class CreateFirstAdminCommand extends Command
{
    public const PASSWORD_ENV_VAR = 'STOCKFLOW_FIRST_ADMIN_PASSWORD';

    /**
     * Intentionally omits any `--password` CLI option to prevent process-list leakage (BR-21).
     */
    protected $signature = 'stockflow:create-first-admin
        {--name= : Full name for the initial Admin account}
        {--email= : Email address for the initial Admin account}
        {--password-stdin : Read the Admin password from standard input}';

    protected $description = 'Provision the initial StockFlow Admin account when no valid Admin exists.';

    public function handle(FirstAdminProvisioningService $provisioningService): int
    {
        $name = $this->resolveName();
        $email = $this->resolveEmail();

        if ($name === '' || $email === '') {
            $this->error('Both name and email are required to provision the first Admin account.');

            return self::FAILURE;
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        try {
            $admin = $provisioningService->provision($name, $email, $password);
        } catch (FirstAdminAlreadyExistsException|InvalidArgumentException|LogicException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            'Initial Admin account created successfully (id=%s, email=%s).',
            (string) $admin->getKey(),
            $admin->email,
        ));

        return self::SUCCESS;
    }

    private function resolveName(): string
    {
        $optionName = $this->option('name');
        if (is_string($optionName) && trim($optionName) !== '') {
            return trim($optionName);
        }

        if ($this->input->isInteractive()) {
            $answer = $this->ask('Admin full name');

            return is_string($answer) ? trim($answer) : '';
        }

        return '';
    }

    private function resolveEmail(): string
    {
        $optionEmail = $this->option('email');
        if (is_string($optionEmail) && trim($optionEmail) !== '') {
            return trim($optionEmail);
        }

        if ($this->input->isInteractive()) {
            $answer = $this->ask('Admin email address');

            return is_string($answer) ? trim($answer) : '';
        }

        return '';
    }

    private function resolvePassword(): ?string
    {
        if ((bool) $this->option('password-stdin')) {
            $raw = fgets(STDIN);
            if ($raw === false) {
                $this->error('Failed to read password from standard input.');

                return null;
            }

            return rtrim($raw, "\r\n");
        }

        $envPassword = getenv(self::PASSWORD_ENV_VAR);
        if (is_string($envPassword) && $envPassword !== '') {
            return $envPassword;
        }

        if ($this->input->isInteractive()) {
            $first = $this->secret('Admin password (12-72 bytes)');
            if (! is_string($first) || $first === '') {
                $this->error('Password cannot be empty.');

                return null;
            }

            $confirmation = $this->secret('Confirm admin password');
            if (! is_string($confirmation) || ! hash_equals($first, $confirmation)) {
                $this->error('Password confirmation does not match.');

                return null;
            }

            return $first;
        }

        $this->error(sprintf(
            'Password must be provided via interactive prompt, --password-stdin, or the %s environment variable.',
            self::PASSWORD_ENV_VAR,
        ));

        return null;
    }
}
