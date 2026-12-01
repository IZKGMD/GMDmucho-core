<?php
declare(strict_types=1);

namespace MuchoCore\Social;

use MuchoCore\Http\Request;
use MuchoCore\Http\Response;
use Throwable;

final readonly class MessageController
{
    public function __construct(private MessageService $service) {}

    private function gjp(Request $r): string
    {
        return $r->gdCredential();
    }

    public function getMessages(Request $r): Response
    {
        try {
            return Response::text(
                $this->service->getMessages(
                    $r->postInt('accountID'),
                    $this->gjp($r),
                    max(0, $r->postInt('page')),
                    $r->postInt('getSent') === 1
                )
            );
        } catch (Throwable) {
            return Response::text('-1');
        }
    }

    public function readMessage(Request $r): Response
    {
        try {
            return Response::text(
                $this->service->readMessage(
                    $r->postInt('accountID'),
                    $this->gjp($r),
                    $r->postInt('messageID')
                )
            );
        } catch (Throwable) {
            return Response::text('-1');
        }
    }

    public function sendMessage(Request $r): Response
    {
        MessageTrace::emit('controller', 'called');
        try {
            $saved = $this->service->sendMessage(
                $r->postInt('accountID'),
                $this->gjp($r),
                $r->postInt('toAccountID'),
                $r->postString('subject'),
                $r->postString('body')
            );
            MessageTrace::emit('controller', $saved ? 'allowed' : 'rejected');
            return Response::text($saved ? '1' : '-1');
        } catch (Throwable) {
            // Keep the native protocol response and do not expose sensitive
            // exception messages or raw POST data to the diagnostic log.
            MessageTrace::emit('controller', 'exception');
            return Response::text('-1');
        }
    }

    public function deleteMessage(Request $r): Response
    {
        try {
            if (array_key_exists('messages', $r->post)) {
                $direction = array_key_exists('isSender', $r->post) ? $r->postInt('isSender', -2) : -1;
                if (array_key_exists('isSender', $r->post) && !in_array($direction, [0, 1], true)) {
                    return Response::text('-1');
                }
                return Response::text($this->service->deleteMessages(
                    $r->postInt('accountID'), $this->gjp($r), $r->postString('messages'), $direction
                ) ? '1' : '-1');
            }
            return Response::text(
                $this->service->deleteMessage(
                    $r->postInt('accountID'),
                    $this->gjp($r),
                    $r->postInt('messageID'),
                    $r->postInt('isSender') === 1
                ) ? '1' : '-1'
            );
        } catch (Throwable) {
            return Response::text('-1');
        }
    }
}
