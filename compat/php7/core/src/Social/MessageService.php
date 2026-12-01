<?php

declare (strict_types=1);
namespace MuchoCore\Social;

use MuchoCore\Account\AccountAuthenticator;
use MuchoCore\Protocol\GdMessageEncoder;
final class MessageService
{
    public function __construct(MessageRepository $repository, AccountAuthenticator $auth, GdMessageEncoder $encoder, RelationshipRepository $relationships)
    {
        $this->repository = $repository;
        $this->auth = $auth;
        $this->encoder = $encoder;
        $this->relationships = $relationships;
    }
    public function getMessages(int $id, string $gjp, int $page, bool $sent): string
    {
        $this->auth->authenticate($id, $gjp);
        $page = min(1000, max(0, $page));
        return $this->encoder->encodeList($this->repository->list($id, $sent, $page), $this->repository->count($id, $sent), max(0, $page) * 10, 10, $sent);
    }
    public function readMessage(int $id, string $gjp, int $messageId): string
    {
        $this->auth->authenticate($id, $gjp);
        $m = $this->repository->read($messageId, $id);
        if (!$m) {
            return '-1';
        }
        return $this->encoder->encodeMessage($m, (int) $m['account_id'] === $id);
    }
    public function sendMessage(int $id, string $gjp, int $to, string $subject, string $body): bool
    {
        $this->auth->authenticate($id, $gjp);
        if ($this->repository->isMessageBanned($id)) {
            return false;
        }
        if ($to <= 0 || $subject === '' || $body === '' || strlen($subject) > 255 || strlen($body) > 65535 || !$this->relationships->canMessage($id, $to)) {
            return false;
        }
        return $this->repository->send($id, $to, $subject, $body);
    }
    public function deleteMessages(int $id, string $gjp, string $wireIds, int $direction): bool
    {
        $this->auth->authenticate($id, $gjp);
        if (strlen($wireIds) > 200 || preg_match('/\A[1-9][0-9]*(?:,[1-9][0-9]*){0,9}\z/D', $wireIds) !== 1) {
            return false;
        }
        $ids = [];
        foreach (explode(',', $wireIds) as $value) {
            $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($parsed === false) {
                return false;
            }
            $ids[] = $parsed;
        }
        return $this->repository->deleteMany($ids, $id, $direction);
    }

    public function deleteMessage(int $id, string $gjp, int $messageId, bool $sent): bool
    {
        $this->auth->authenticate($id, $gjp);
        return $messageId > 0 && $this->repository->delete($messageId, $id, $sent);
    }
    private $repository;
    private $auth;
    private $encoder;
    private $relationships;
}
