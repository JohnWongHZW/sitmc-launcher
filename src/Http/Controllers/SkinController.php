<?php

namespace SITMinecraft\Launcher\Http\Controllers;

use App\Models\Player;
use App\Models\Texture;
use App\Models\User;
use Blessing\Filter;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use SITMinecraft\Launcher\Auth\TokenVerifier;
use SITMinecraft\Launcher\Skin\TextureRules;

/**
 * The skin endpoints the launcher uses on behalf of a signed-in player.
 *
 * Blessing Skin's own JSON API is guarded by Laravel Passport, while the launcher
 * holds the OpenID token it signed in with; those are two different credentials,
 * so the launcher cannot call `/api/players/...` directly. Everything here
 * therefore authenticates the launcher token itself and then performs the same
 * work the web controllers do, through the same models and extension events, so
 * texture files, closet rows and equipped textures stay in one shape no matter
 * which surface changed them.
 *
 * The endpoint writes only to textures the caller uploaded, and only to a
 * character the caller owns.
 */
final class SkinController
{
    public function __construct(private Filter $filter) {}

    public function index(Request $request): JsonResponse
    {
        $owner = $this->resolveOwner($request);
        if ($owner instanceof JsonResponse) {
            return $owner;
        }

        $playerName = trim((string) $request->query('player'));
        if ($playerName === '') {
            return $this->failure('missing_player', 'A character name is required.');
        }

        $player = Player::where('uid', $owner->uid)->where('name', $playerName)->first();
        if ($player === null) {
            return $this->failure('unknown_player', 'That character does not belong to this account.', 404);
        }

        return response()->json([
            'player' => [
                'name' => $player->name,
                'skin' => $this->textureView($player->skin),
                'cape' => $this->textureView($player->cape),
            ],
            'textures' => $owner->closet()
                ->orderBy('user_closet.texture_tid')
                ->get()
                ->map(fn (Texture $texture): array => $this->textureView($texture))
                ->all(),
            'limits' => [
                'max_texture_width' => $this->maxTextureWidth(),
                'max_upload_file_size_kb' => $this->maxUploadFileSizeKb(),
            ],
        ]);
    }

    public function upload(Request $request): JsonResponse
    {
        $owner = $this->resolveOwner($request);
        if ($owner instanceof JsonResponse) {
            return $owner;
        }

        $playerName = trim((string) $request->input('player', ''));
        if ($playerName === '') {
            return $this->failure('missing_player', 'A character name is required.');
        }
        if (Player::where('uid', $owner->uid)->where('name', $playerName)->doesntExist()) {
            return $this->failure('unknown_player', 'That character does not belong to this account.', 404);
        }

        $type = (string) $request->input('type', '');
        if (! in_array($type, TextureRules::TYPES, true)) {
            return $this->failure('invalid_type', 'Type must be steve, alex or cape.', 422);
        }

        $bytes = $this->uploadedBytes($request);
        if ($bytes === null || $bytes === '') {
            return $this->failure('missing_file', 'The request must carry the PNG texture as raw body or multipart file.');
        }

        $maxKilobytes = $this->maxUploadFileSizeKb();
        if (strlen($bytes) > $maxKilobytes * 1024) {
            return $this->failure(
                'file_too_large',
                "The texture exceeds the {$maxKilobytes} KB size limit this site accepts.",
                413
            );
        }

        $size = @getimagesizefromstring($bytes);
        if ($size === false || $size[2] !== IMAGETYPE_PNG) {
            return $this->failure('invalid_image', 'The texture must be a PNG image.', 422);
        }

        [$width, $height] = $size;
        $problem = TextureRules::dimensionProblem($type, $width, $height, $this->maxTextureWidth());
        if ($problem !== null) {
            return $this->failure('invalid_size', $problem, 422);
        }

        $name = trim((string) $request->input('name', ''));
        if ($name === '') {
            return $this->failure('missing_name', 'A texture name is required.');
        }

        if (! TextureRules::nameAllowed($name, option('texture_name_regexp'))) {
            return $this->failure('invalid_name', 'That texture name is not allowed on this site.', 422);
        }

        $rawHash = hash('sha256', $bytes);
        $storedBytes = $this->sanitizePng($bytes);
        $hash = hash('sha256', $storedBytes);

        // Check both the Imagick-sanitized hash (matches web uploads) and the
        // raw byte hash (matches textures uploaded by older versions of this
        // plugin) so identical textures deduplicate across both surfaces.
        $candidateHashes = array_values(array_unique([$hash, $rawHash]));
        $duplicate = Texture::whereIn('hash', $candidateHashes)
            ->where(fn ($query) => $query->where('public', true)->orWhere('uploader', $owner->uid))
            ->get()
            ->first(static fn (Texture $candidate): bool => TextureRules::sameSlotCategory((string) $candidate->type, $type));

        if ($duplicate !== null) {
            $alreadyInCloset = $owner->closet()->where('texture_tid', $duplicate->tid)->exists();
            if (! $alreadyInCloset) {
                $owner->closet()->attach($duplicate->tid, ['item_name' => $duplicate->name]);
                $duplicate->likes = (int) $duplicate->likes + 1;
                $duplicate->save();
            }

            return response()->json([
                'texture' => $this->textureView($duplicate),
                'created' => false,
            ]);
        }

        $isPublic = filter_var(
            $request->input('public', true),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE
        );

        $texture = new Texture();
        $texture->name = $name;
        $texture->type = $type;
        $texture->hash = $hash;
        $texture->size = max(1, (int) ceil(strlen($storedBytes) / 1024));
        $texture->public = $isPublic ?? true;
        $texture->uploader = $owner->uid;
        $texture->likes = 1;
        $texture->upload_at = now();
        $texture->save();

        /** @var \Illuminate\Filesystem\FilesystemAdapter $disk */
        $disk = Storage::disk('textures');
        if ($disk->missing($hash)) {
            $disk->put($hash, $storedBytes);
        }

        $owner->closet()->syncWithoutDetaching([$texture->tid => ['item_name' => $name]]);

        $this->filter->apply('uploaded_texture', [$texture]);

        return response()->json([
            'texture' => $this->textureView($texture),
            'created' => true,
        ]);
    }

    public function equip(Request $request, Dispatcher $dispatcher): JsonResponse
    {
        $owner = $this->resolveOwner($request);
        if ($owner instanceof JsonResponse) {
            return $owner;
        }

        $playerName = trim((string) $request->input('player', ''));
        if ($playerName === '') {
            return $this->failure('missing_player', 'A character name is required.');
        }

        $player = Player::where('uid', $owner->uid)->where('name', $playerName)->first();
        if ($player === null) {
            return $this->failure('unknown_player', 'That character does not belong to this account.', 404);
        }

        // Validate every requested slot before mutating the player so a combined
        // `{skin, cape}` request never leaves the character half-updated on error.
        /** @var array<string, array{tid: int, texture: ?Texture}> $planned */
        $planned = [];
        foreach (['skin', 'cape'] as $slot) {
            if (! $request->has($slot)) {
                continue;
            }

            $tid = (int) $request->input($slot);
            if ($tid === 0) {
                $planned[$slot] = ['tid' => 0, 'texture' => null];
                continue;
            }

            $texture = Texture::find($tid);
            if ($texture === null) {
                return $this->failure('unknown_texture', 'That texture does not exist.', 404);
            }
            if ($texture->type !== $slot && ! ($slot === 'skin' && in_array($texture->type, ['steve', 'alex'], true))) {
                return $this->failure('wrong_texture_type', "Texture {$tid} cannot be used as a {$slot}.", 422);
            }
            if ($owner->closet()->where('texture_tid', $tid)->doesntExist()) {
                return $this->failure('not_in_closet', 'That texture is not in this account\'s closet.', 404);
            }

            $planned[$slot] = ['tid' => $tid, 'texture' => $texture];
        }

        if ($planned === []) {
            return $this->failure('nothing_to_change', 'Provide a skin or cape texture id.');
        }

        foreach ($planned as $slot => $change) {
            if ($change['texture'] !== null) {
                $dispatcher->dispatch('player.texture.updating', [$player, $change['texture']]);
            }
            $player->{'tid_'.$slot} = $change['tid'];
        }

        $player->save();
        $player->unsetRelation('skin');
        $player->unsetRelation('cape');

        foreach ($planned as $slot => $change) {
            if ($change['texture'] === null) {
                $dispatcher->dispatch('player.texture.reset', [$player, $slot]);
            } else {
                $dispatcher->dispatch('player.texture.updated', [$player, $change['texture']]);
            }
        }

        return response()->json([
            'player' => [
                'name' => $player->name,
                'skin' => $this->textureView($player->skin),
                'cape' => $this->textureView($player->cape),
            ],
        ]);
    }

    /**
     * Takes a texture out of the caller's closet, unequipping it first from any
     * of the caller's characters currently wearing it.
     *
     * The texture row and its file stay on the site, exactly as the website's own
     * closet behaves: this only ends the account's use of it.
     */
    public function destroy(Request $request, Dispatcher $dispatcher): JsonResponse
    {
        $owner = $this->resolveOwner($request);
        if ($owner instanceof JsonResponse) {
            return $owner;
        }

        $playerName = trim((string) $request->input('player', ''));
        if ($playerName === '') {
            return $this->failure('missing_player', 'A character name is required.');
        }

        $player = Player::where('uid', $owner->uid)->where('name', $playerName)->first();
        if ($player === null) {
            return $this->failure('unknown_player', 'That character does not belong to this account.', 404);
        }

        $tid = (int) $request->input('tid');
        if ($tid <= 0) {
            return $this->failure('missing_texture', 'A texture id is required.');
        }
        if ($owner->closet()->where('texture_tid', $tid)->doesntExist()) {
            return $this->failure('not_in_closet', 'That texture is not in this account\'s closet.', 404);
        }

        $affectedPlayers = Player::where('uid', $owner->uid)
            ->where(static function ($query) use ($tid): void {
                $query->where('tid_skin', $tid)->orWhere('tid_cape', $tid);
            })
            ->get();

        foreach ($affectedPlayers as $affected) {
            $resetSlots = [];
            foreach (['skin', 'cape'] as $slot) {
                if ((int) $affected->{'tid_'.$slot} !== $tid) {
                    continue;
                }

                $affected->{'tid_'.$slot} = 0;
                $resetSlots[] = $slot;
            }

            if ($resetSlots !== []) {
                $affected->save();
                foreach ($resetSlots as $slot) {
                    $dispatcher->dispatch('player.texture.reset', [$affected, $slot]);
                }
            }
        }

        $owner->closet()->detach($tid);

        $texture = Texture::find($tid);
        if ($texture !== null && (int) $texture->likes > 0) {
            $texture->likes = (int) $texture->likes - 1;
            $texture->save();
        }

        $player->refresh();

        return response()->json([
            'player' => [
                'name' => $player->name,
                'skin' => $this->textureView($player->skin),
                'cape' => $this->textureView($player->cape),
            ],
        ]);
    }

    /**
     * Resolves the account that owns the presented token, or the failure response
     * to send back.
     */
    private function resolveOwner(Request $request): User|JsonResponse
    {
        $token = $this->bearerToken($request);
        if ($token === null) {
            return $this->failure('missing_token', 'A Bearer token is required.', 401);
        }

        $verifier = app(TokenVerifier::class);
        $playerName = $verifier->verifiedPlayer($token);
        if ($playerName === null) {
            return $this->failure('invalid_token', 'The launcher session is no longer valid.', 401);
        }

        $player = Player::where('name', $playerName)->first();
        if ($player === null || $player->user === null) {
            return $this->failure('unknown_player', 'No character on this site matches the token.', 404);
        }

        return $player->user;
    }

    private function bearerToken(Request $request): ?string
    {
        $header = (string) $request->header('Authorization', '');
        if (stripos($header, 'Bearer ') !== 0) {
            return null;
        }

        $token = trim(substr($header, 7));

        return $token === '' ? null : $token;
    }

    private function uploadedBytes(Request $request): ?string
    {
        $file = $request->file('file');
        if ($file !== null && $file->isValid()) {
            $contents = @file_get_contents($file->getRealPath());

            return is_string($contents) ? $contents : null;
        }

        $raw = $request->getContent();

        return is_string($raw) ? $raw : null;
    }

    /**
     * Strips ancillary PNG metadata chunks and normalizes compression with
     * Imagick — matching Blessing Skin's web uploader (`SkinlibController`) —
     * so identical textures hash identically across web and launcher uploads.
     * Falls back to the original PNG bytes if Imagick is unavailable.
     */
    private function sanitizePng(string $bytes): string
    {
        if (! class_exists(\Intervention\Image\Facades\Image::class)) {
            return $bytes;
        }

        try {
            $image = \Intervention\Image\Facades\Image::make($bytes);
            $core = $image->getCore();
            if ($core instanceof \Imagick) {
                $core->setOption('png:compression-filter', '0');
                $core->setOption('png:compression-level', '9');
                $core->setOption('png:compression-strategy', '0');
                $core->setOption('png:exclude-chunk', 'all');
                $core->stripImage();
                $encoded = $image->encode('png')->getEncoded();

                if (is_string($encoded) && $encoded !== '') {
                    return $encoded;
                }
            }
        } catch (\Throwable) {
            // Fall back to the validated original PNG bytes.
        }

        return $bytes;
    }

    private function maxTextureWidth(): int
    {
        return TextureRules::resolveMaxWidth(
            option('max_texture_width', TextureRules::DEFAULT_MAX_TEXTURE_WIDTH)
        );
    }

    private function maxUploadFileSizeKb(): int
    {
        return max(1, (int) option('max_upload_file_size', 1024));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function textureView(?Texture $texture): ?array
    {
        if ($texture === null || $texture->tid === 0) {
            return null;
        }

        $pivotName = null;
        if (isset($texture->pivot) && isset($texture->pivot->item_name)) {
            $trimmed = trim((string) $texture->pivot->item_name);
            if ($trimmed !== '') {
                $pivotName = $trimmed;
            }
        }

        return [
            'tid' => $texture->tid,
            'name' => $pivotName ?? $texture->name,
            'type' => $texture->type,
            'model' => $texture->model,
            'public' => (bool) $texture->public,
            // Served by the site's own static texture route, so a private
            // texture stays as unreachable as the site already makes it.
            'url' => url("/textures/{$texture->hash}"),
        ];
    }

    private function failure(string $code, string $message, int $status = 400): JsonResponse
    {
        return response()->json([
            'error' => $code,
            'message' => $message,
        ], $status);
    }
}
