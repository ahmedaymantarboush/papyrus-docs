<?php

namespace AhmedTarboush\PapyrusDocs\Tests\Fixtures\Inference;

class RuleController
{
    public function literalAccepted()
    {
        return response()->json(['ok' => true], 202);
    }

    public function noContentDelete()
    {
        return response()->noContent();
    }

    public function abortTeapot()
    {
        abort(418, 'teapot');
    }

    public function throwsConflict()
    {
        throw new FixtureConflictException('busy');
    }

    public function throwsQuota()
    {
        throw new FixtureQuotaException('quota exceeded');
    }

    public function throwsRateLimited()
    {
        throw new FixtureRateLimitException('slow down');
    }

    public function throwsGone()
    {
        throw new FixtureGoneException('gone');
    }

    public function throwsGuardAnd()
    {
        throw new FixtureGuardAndException('gated');
    }

    public function throwsGuardOr()
    {
        throw new FixtureGuardOrException('unavailable');
    }

    public function denyRequest(FixtureDenyRequest $request)
    {
        return ['ok' => true];
    }

    public function allowRequest(FixtureAllowRequest $request)
    {
        return ['ok' => true];
    }

    public function bound(FixturePost $post)
    {
        return ['id' => $post->id];
    }

    /**
     * @papyrus-status 203
     */
    public function docOverrides()
    {
        return ['ok' => true];
    }

    public function doxygenOnly()
    {
        return ['ok' => true];
    }

    public function resourceShape()
    {
        return new FixturePostResource(FixturePost::first());
    }

    public function flatResourceShape()
    {
        return new FixtureFlatPostResource(FixturePost::first());
    }
}
