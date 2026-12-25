<?php

namespace App\Core\Http;

use Illuminate\Http\Request;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Session\Middleware\StartSession as FrameworkStartSession;

/**
 * Requests a page sends by itself (prices while typing, live parts, search) run beside what the person does.
 * Writing back the session they read at their start would wipe a message saved in the meantime,
 * so they only keep the session alive unless they changed something in it.
 */
class StartSession extends FrameworkStartSession
{
    protected function startSession(Request $request, $session)
    {
        $session = parent::startSession($request, $session);
        $request->attributes->set('session.before', $session->all());

        return $session;
    }

    /** @param Request $request */
    protected function saveSession($request)
    {
        $session = $this->manager->driver();
        if (! ($request->ajax() || $request->expectsJson()) || $session->all() !== $request->attributes->get('session.before')) {
            parent::saveSession($request);

            return;
        }

        $handler = $session->getHandler();
        if ($handler instanceof CacheBasedSessionHandler) {
            $handler->getCache()->touch($session->getId(), $this->getSessionLifetimeInSeconds());
        } elseif (($now = $handler->read($session->getId())) !== '') {
            $handler->write($session->getId(), $now);
        }
    }
}
