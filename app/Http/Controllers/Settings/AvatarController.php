<?php

declare(strict_types=1);

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateAvatarRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class AvatarController extends Controller
{
    public function store(UpdateAvatarRequest $request): RedirectResponse
    {
        $user = $request->user();

        $this->deleteOldAvatar($user->avatar_url);

        $path = $request->file('avatar')->store('avatars', 'public');
        $user->update([
            'avatar_url' => '/storage/'.$path,
        ]);

        return redirect()
            ->route('settings.profile.edit')
            ->with('status', 'アイコン画像を更新しました。');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        $this->deleteOldAvatar($user->avatar_url);

        $user->update([
            'avatar_url' => null,
        ]);

        return redirect()
            ->route('settings.profile.edit')
            ->with('status', 'アイコン画像を削除しました。');
    }

    private function deleteOldAvatar(?string $avatarUrl): void
    {
        if (! $avatarUrl) {
            return;
        }

        $prefix = '/storage/';
        $pos = strpos($avatarUrl, $prefix);
        if ($pos !== false) {
            $relativePath = substr($avatarUrl, $pos + strlen($prefix));
            Storage::disk('public')->delete($relativePath);
        }
    }
}
