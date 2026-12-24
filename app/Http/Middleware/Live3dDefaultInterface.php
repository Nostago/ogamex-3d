<?php

namespace OGame\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Makes the 3D interface the only directly reachable one.
 *
 * The 3D interface still shows several original pages in a frame and uses the
 * original AJAX endpoints. Only pages opened directly in a browser tab are
 * redirected, therefore every action keeps its original controller.
 */
class Live3dDefaultInterface
{
    /** Classic page route => area of the 3D interface. Forms, AJAX and overlays are deliberately not listed. */
    private const array AREAS = [
        'overview.index' => 'planet',
        'resources.index' => 'buildings',
        'resources.settings' => 'production',
        'facilities.index' => 'buildings',
        'research.index' => 'research',
        'shipyard.index' => 'ships',
        'defense.index' => 'defense',
        'fleet.index' => 'fleets',
        'fleet.movement' => 'movement',
        'galaxy.index' => 'galaxy',
        'planetMove.index' => 'galaxy',
        'messages.index' => 'messages',
        'chat.index' => 'messages',
        'merchant.index' => 'merchant',
        'merchant.market' => 'merchant',
        'merchant.scrap' => 'merchant',
        'merchant.resource-market' => 'market',
        'alliance.index' => 'alliance',
        'alliance.info' => 'alliance',
        'alliance.application.form' => 'alliance',
        'premium.index' => 'officers',
        'shop.index' => 'shop',
        'characterclass.index' => 'characterclass',
        'options.index' => 'options',
        'highscore.index' => 'highscore',
        'buddies.index' => 'buddies',
        'rewards.index' => 'rewards',
        'commerce.prices' => 'admin',
        'admin.serversettings.index' => 'admin',
        'admin.rules.index' => 'admin',
        'admin.fleettiming.index' => 'admin',
        'admin.server-administration.index' => 'admin',
        'admin.developershortcuts.index' => 'admin',
    ];

    public function handle(Request $request, Closure $next): mixed
    {
        $area = self::AREAS[(string)$request->route()?->getName()] ?? null;
        if ($area === null || config('live3d.classic_interface') || !$request->isMethodSafe()
            || $request->ajax() || $request->expectsJson() || $this->isEmbedded($request)) {
            return $next($request);
        }
        return redirect()->to(route('live3d.index').'#'.$area);
    }

    /** Browsers state whether a page fills a tab or a frame. Older ones only reveal the 3D context. */
    private function isEmbedded(Request $request): bool
    {
        $destination = $request->headers->get('Sec-Fetch-Dest');
        return $destination === null ? $request->attributes->get('live3d') === true : $destination !== 'document';
    }
}
