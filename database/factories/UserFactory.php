<?php

namespace Database\Factories;

use App\Models\Empresa;
use App\Models\User;
use App\Services\DoisFatores;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            // A HelpFlux, criada pela migração: o teste que precisa de outra
            // empresa diz qual.
            'empresa_id' => Empresa::PRINCIPAL,
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
            // Com o aplicativo ligado, como todo usuário depois do primeiro
            // login (11/12/2026). O teste que precisa do primeiro login usa
            // semDoisFatores().
            'dois_fatores_segredo' => DoisFatores::novoSegredo(),
            'dois_fatores_confirmado_em' => now(),
        ];
    }

    /** Quem ainda não ligou o aplicativo: o login pede para ligar. */
    public function semDoisFatores(): static
    {
        return $this->state(fn (array $attributes) => [
            'dois_fatores_segredo' => null,
            'dois_fatores_confirmado_em' => null,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
