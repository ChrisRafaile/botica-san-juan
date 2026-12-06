<?php

namespace App\Console\Commands;

use App\Models\Usuario;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Crea o actualiza una cuenta de administrador.
 *
 * La contraseña nunca va en la línea de comandos ni en el código: se lee de la
 * variable de entorno ADMIN_PASSWORD o se pregunta sin eco. El modelo la cifra
 * con el cast `hashed`, así que en la base solo queda el hash.
 *
 * Busca la cuenta por DNI y, si no, por correo: así se puede volver a correr
 * para cambiar la contraseña o corregir el nombre sin duplicarla.
 */
class CrearAdministrador extends Command
{
    protected $signature = 'usuarios:administrador
        {--dni= : DNI de 8 dígitos}
        {--nombre= : Nombre completo}
        {--email= : Correo con el que también puede ingresar}';

    protected $description = 'Crea o actualiza una cuenta con rol administrador (contraseña desde ADMIN_PASSWORD o pregunta oculta)';

    public function handle(): int
    {
        $datos = [
            'dni'    => trim((string) $this->option('dni')),
            'nombre' => trim((string) $this->option('nombre')),
            'email'  => mb_strtolower(trim((string) $this->option('email'))),
        ];

        $password = (string) (getenv('ADMIN_PASSWORD') ?: '');
        if ($password === '' && $this->input->isInteractive()) {
            $password = (string) $this->secret('Contraseña');
        }

        $validador = Validator::make($datos + ['password' => $password], [
            'dni'      => ['required', 'digits:8'],
            'nombre'   => ['required', 'string', 'max:255'],
            'email'    => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:8'],
        ]);
        if ($validador->fails()) {
            foreach ($validador->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $usuario = Usuario::where('dni', $datos['dni'])->first()
            ?? Usuario::whereRaw('lower(email) = ?', [$datos['email']])->first();

        $otro = Usuario::whereRaw('lower(email) = ?', [$datos['email']])
            ->when($usuario, fn ($q) => $q->where('id', '!=', $usuario->id))
            ->exists();
        if ($otro) {
            $this->error("El correo {$datos['email']} ya pertenece a otra cuenta.");

            return self::FAILURE;
        }

        $nuevo = ! $usuario;
        $usuario ??= new Usuario();
        $usuario->fill($datos + ['password' => $password, 'rol' => 'administrador'])->save();

        $this->info(($nuevo ? 'Creada' : 'Actualizada')." la cuenta de administrador #{$usuario->id} ({$usuario->dni}, {$usuario->email}).");

        return self::SUCCESS;
    }
}
