import { execFileSync } from 'node:child_process';

export default function globalSetup() {
    const code = `
        $emails = [
            'browser-en-desktop@example.com',
            'browser-en-mobile@example.com',
            'browser-ms-desktop@example.com',
            'browser-ms-mobile@example.com',
            'browser-passkeys@example.com',
            'browser-offline@example.com',
        ];
        App\\Features\\Aqd\\Models\\User::query()->whereIn('email', $emails)->delete();
        foreach ($emails as $email) {
            $user = App\\Features\\Aqd\\Models\\User::query()->firstOrNew(['email' => $email]);
            $user->forceFill([
                'name' => 'Browser User',
                'password' => Illuminate\\Support\\Facades\\Hash::make('password'),
                'email_verified_at' => now(),
            ])->save();
            $profile = $user->financialProfiles()->firstOrCreate(
                ['name' => 'Personal'],
                ['base_currency' => 'MYR', 'timezone' => 'Asia/Kuala_Lumpur'],
            );
            $profile->members()->firstOrCreate(
                ['user_id' => $user->getKey()],
                ['role' => App\\Features\\Aqd\\Domain\\Enums\\MemberRole::Owner, 'accepted_at' => now()],
            );
        }
    `;

    execFileSync('php', ['artisan', 'tinker', '--execute', code], { stdio: 'inherit' });
}
