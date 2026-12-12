<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

use function Laravel\Prompts\password;
use function Laravel\Prompts\text;

/**
 * Creates the panel administrator, or sets a new password if the email already exists.
 */
class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin';

    protected $description = 'Crea el administrador del panel o le cambia la contraseña';

    public function handle(): int
    {
        $email = mb_strtolower(trim(text(
            label: 'Correo del administrador',
            required: 'Escribe el correo.',
            validate: fn (string $value) => Validator::make(['email' => trim($value)], ['email' => 'email'])->fails()
                ? 'El correo no es válido.'
                : null,
        )));

        $user = User::firstWhere('email', $email);

        if ($user) {
            $this->components->warn('Ya existe un administrador con ese correo: se le cambiará la contraseña.');
        } elseif (User::exists()) {
            $this->components->warn('Ya hay otro usuario con acceso al panel: '.User::pluck('email')->implode(', ').'. Se creará uno más.');
        }

        $password = password(
            label: 'Contraseña (mínimo 8 caracteres)',
            required: 'Escribe la contraseña.',
            validate: fn (string $value) => mb_strlen($value) < 8 ? 'La contraseña debe tener al menos 8 caracteres.' : null,
        );

        if (password(label: 'Repite la contraseña', required: true) !== $password) {
            $this->components->error('Las contraseñas no coinciden. No se cambió nada.');

            return self::FAILURE;
        }

        if ($user) {
            $user->update(['password' => $password]);
            $this->components->info("Contraseña actualizada para {$email}.");
        } else {
            User::create(['name' => 'Administrador', 'email' => $email, 'password' => $password]);
            $this->components->info("Administrador creado: {$email}.");
        }

        return self::SUCCESS;
    }
}
