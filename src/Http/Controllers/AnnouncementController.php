<?php

namespace SITMinecraft\Launcher\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use SITMinecraft\Launcher\Announcement\AnnouncementBuilder;
use SITMinecraft\Launcher\Announcement\AnnouncementRepository;
use SITMinecraft\Launcher\Interop\InteropRules;

/**
 * The public endpoint the launcher downloads remote announcements from.
 *
 * The body is a bare JSON array: the launcher parses the response as the array
 * itself, so a wrapper object would be read as an empty document. It is also the
 * only endpoint that decides which announcements are current — entries outside
 * their window, disabled ones and entries breaking a client rule are dropped
 * before the document is written.
 *
 * The launcher appends `?version=` and `?channel=` for future targeting. Nothing
 * is filtered on them today, so the document stays valid for every caller.
 */
final class AnnouncementController
{
    public function __construct(private AnnouncementRepository $repository) {}

    public function index(Request $request): Response
    {
        $builder = new AnnouncementBuilder();
        $entries = $builder->build($this->repository->rows());
        $body = $builder->encode($entries);
        $etag = InteropRules::etag($body);
        $cacheControl = 'no-cache, must-revalidate';

        if (InteropRules::ifNoneMatch($request->header('If-None-Match'), $etag)) {
            return response('', 304, [
                'ETag' => $etag,
                'Cache-Control' => $cacheControl,
            ]);
        }

        return response($body, 200, [
            'Content-Type' => 'application/json',
            'ETag' => $etag,
            'Cache-Control' => $cacheControl,
        ]);
    }
}
