<?php

declare(strict_types=1);

namespace MuchoCore\Social;

use MuchoCore\Account\AccountAuthenticator;
use PDO;
use RuntimeException;
use Throwable;

/**
 * GD 2.209 server-side thread semantics.
 *
 * Query/wire framing remains provisional until redacted official captures.
 * All membership and invitation decisions are enforced by the database.
 */
final readonly class ThreadService
{
    public function __construct(
        private PDO $db,
        private AccountAuthenticator $auth,
    ) {}

    private function authorize(int $accountId, string $credential): void
    {
        $this->auth->authenticate($accountId, $credential);
    }

    private function threadForMember(int $accountId, int $threadId): ?array
    {
        if ($threadId < 1) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT t.id,t.title,t.description,t.emote,t.invite_owner_only,
                    t.is_dm,t.owner_account_id,t.is_closed,t.updated_at,
                    m.last_cleared_message_id,m.last_read_message_id
             FROM mucho_threads t
             INNER JOIN mucho_thread_members m ON m.thread_id=t.id
             WHERE t.id=:thread AND m.account_id=:account
             LIMIT 1'
        );
        $stmt->execute(['thread' => $threadId, 'account' => $accountId]);
        $thread = $stmt->fetch(PDO::FETCH_ASSOC);
        return $thread ?: null;
    }

    private function validTitle(string $title): ?string
    {
        $title = trim($title);
        if ($title === '' || mb_strlen($title, 'UTF-8') > 120 ||
            preg_match('/[\x00-\x1F\x7F]/', $title)) {
            return null;
        }
        return $title;
    }

    public function create(int $accountId, string $credential, string $title): int
    {
        $this->authorize($accountId, $credential);
        $title = $this->validTitle($title);
        if ($title === null) {
            return 0;
        }

        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare(
                'INSERT INTO mucho_threads (owner_account_id,title)
                 VALUES (:owner,:title)'
            );
            $stmt->execute(['owner' => $accountId, 'title' => $title]);
            $id = (int)$this->db->lastInsertId();
            $stmt = $this->db->prepare(
                'INSERT INTO mucho_thread_members (thread_id,account_id)
                 VALUES (:thread,:owner)'
            );
            $stmt->execute(['thread' => $id, 'owner' => $accountId]);
            $this->db->commit();
            return $id;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function modify(int $accountId, string $credential, int $threadId, string $action, string $title = ''): bool
    {
        $this->authorize($accountId, $credential);
        if ($threadId <= 0 || !in_array($action, ['rename','close'], true)) {
            return false;
        }
        if ($action === 'rename') {
            $title = $this->validTitle($title);
            if ($title === null) {
                return false;
            }
        }

        $this->db->beginTransaction();
        try {
            // Revalidate ownership and membership under the same thread
            // lock used by ownership transfer, leave and kick.
            $thread = $this->lockThread($threadId);
            if (!$thread || (int)$thread['owner_account_id'] !== $accountId
                || !$this->hasMember($threadId, $accountId)
                || ($action === 'rename' && (int)$thread['is_closed'] !== 0)) {
                $this->db->rollBack();
                return false;
            }
            if ($action === 'rename') {
                $q = $this->db->prepare('UPDATE mucho_threads SET title=? WHERE id=? AND owner_account_id=? AND is_closed=0');
                $q->execute([$title,$threadId,$accountId]);
            } else {
                $q = $this->db->prepare('UPDATE mucho_threads SET is_closed=1 WHERE id=? AND owner_account_id=?');
                $q->execute([$threadId,$accountId]);
            }
            // An unchanged title or already closed conversation is an
            // idempotent success, not evidence that permission was lost.
            if (!$this->db->commit()) {
                throw new RuntimeException('Unable to commit thread modification');
            }
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function leave(int $accountId, string $credential, int $threadId): bool
    {
        $this->authorize($accountId, $credential);
        if ($threadId <= 0) {
            return false;
        }
        $this->db->beginTransaction();
        try {
            $thread = $this->lockThread($threadId);
            if (!$thread || (int)$thread['owner_account_id'] === $accountId
                || !$this->hasMember($threadId, $accountId)) {
                $this->db->rollBack();
                return false;
            }
            $q = $this->db->prepare(
                'SELECT COALESCE(MAX(id),0) FROM mucho_thread_messages
                 WHERE thread_id=:thread'
            );
            $q->execute(['thread'=>$threadId]);
            $latest = (int)$q->fetchColumn();
            $former = $this->db->prepare(
                "INSERT INTO mucho_thread_former_members
                 (thread_id,account_id,reason,last_visible_message_id)
                 VALUES (:thread,:account,'left',:latest)
                 ON DUPLICATE KEY UPDATE reason='left',
                   last_visible_message_id=VALUES(last_visible_message_id),
                   left_at=UTC_TIMESTAMP()"
            );
            $former->execute([
                'thread'=>$threadId,'account'=>$accountId,'latest'=>$latest
            ]);
            $stmt = $this->db->prepare(
                'DELETE FROM mucho_thread_members
                 WHERE thread_id=:thread AND account_id=:account'
            );
            $stmt->execute(['thread'=>$threadId,'account'=>$accountId]);
            if ($stmt->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            // A departing member's pending invitations must not occupy seats.
            $pending = $this->db->prepare("DELETE FROM mucho_thread_invites
                WHERE thread_id=? AND inviter_account_id=? AND status='pending'");
            $pending->execute([$threadId,$accountId]);
            if (!$this->db->commit()) {
                throw new RuntimeException('Unable to commit departure');
            }
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Lock the conversation first, before reading or mutating membership. */
    private function lockThread(int $threadId): array
    {
        $q = $this->db->prepare('SELECT owner_account_id,is_closed,is_dm
            FROM mucho_threads WHERE id=? FOR UPDATE');
        $q->execute([$threadId]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        $q->closeCursor();
        return $row ?: [];
    }

    private function hasMember(int $threadId, int $accountId): bool
    {
        $q = $this->db->prepare('SELECT 1 FROM mucho_thread_members
            WHERE thread_id=? AND account_id=? FOR UPDATE');
        $q->execute([$threadId,$accountId]);
        $found = $q->fetchColumn() !== false;
        $q->closeCursor();
        return $found;
    }

    private function eligibleInvitation(int $actor, int $target): bool
    {
        $q = $this->db->prepare('SELECT COUNT(*) FROM accounts
            WHERE account_id IN (?,?) AND is_active=1 AND is_banned=0');
        $q->execute([$actor,$target]);
        if ((int)$q->fetchColumn() !== 2) {
            return false;
        }
        $q = $this->db->prepare('SELECT 1 FROM blocks
            WHERE (account_id=? AND blocked_account_id=?)
               OR (account_id=? AND blocked_account_id=?) LIMIT 1');
        $q->execute([$actor,$target,$target,$actor]);
        return $q->fetchColumn() === false;
    }

    public function invite(int $accountId, string $credential, int $threadId, int $target): bool
    {
        $this->authorize($accountId, $credential);
        if ($threadId <= 0 || $target <= 0 || $target === $accountId) {
            return false;
        }

        $this->db->beginTransaction();
        try {
            $thread = $this->lockThread($threadId);
            if (!$thread || (int)$thread['is_closed'] !== 0 || (int)$thread['is_dm'] !== 0
                || (int)$thread['owner_account_id'] !== $accountId
                || !$this->hasMember($threadId, $accountId)
                || !$this->eligibleInvitation($accountId, $target)
                || $this->hasMember($threadId, $target)) {
                $this->db->rollBack();
                return false;
            }

            // Match native batch invitations: pending invites reserve seats.
            // Re-inviting an existing pending recipient consumes no new seat.
            $count = $this->db->prepare("SELECT
                (SELECT COUNT(*) FROM mucho_thread_members WHERE thread_id=?)
                + (SELECT COUNT(*) FROM mucho_thread_invites
                    WHERE thread_id=? AND status='pending' AND invitee_account_id<>?)");
            $count->execute([$threadId,$threadId,$target]);
            if ((int)$count->fetchColumn() >= 32) {
                $this->db->rollBack();
                return false;
            }

            $stmt = $this->db->prepare("INSERT INTO mucho_thread_invites
                (thread_id,inviter_account_id,invitee_account_id,status)
                VALUES (?,?,?,'pending')
                ON DUPLICATE KEY UPDATE inviter_account_id=VALUES(inviter_account_id),status='pending'");
            $stmt->execute([$threadId,$accountId,$target]);
            if (!$this->db->commit()) {
                throw new RuntimeException('Unable to commit invitation');
            }
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function respondInvite(int $accountId, string $credential, int $invitationId, bool $accept): bool
    {
        $this->authorize($accountId, $credential);
        if ($invitationId <= 0) {
            return false;
        }

        // Resolve the thread without taking an invite lock first. Every
        // membership mutation then takes the same conversation lock first.
        $lookup = $this->db->prepare("SELECT thread_id FROM mucho_thread_invites
            WHERE id=? AND invitee_account_id=? AND status='pending'");
        $lookup->execute([$invitationId,$accountId]);
        $threadId = (int)$lookup->fetchColumn();
        $lookup->closeCursor();
        if ($threadId <= 0) {
            return false;
        }

        $this->db->beginTransaction();
        try {
            $thread = $this->lockThread($threadId);
            $stmt = $this->db->prepare("SELECT inviter_account_id FROM mucho_thread_invites
                WHERE id=? AND thread_id=? AND invitee_account_id=? AND status='pending' FOR UPDATE");
            $stmt->execute([$invitationId,$threadId,$accountId]);
            $inviter = (int)$stmt->fetchColumn();
            $stmt->closeCursor();
            if (!$thread || $inviter <= 0) {
                $this->db->rollBack();
                return false;
            }

            if ($accept) {
                // Pending permission is not permanent: recheck the inviter,
                // recipient and block state before admitting a new member.
                if ((int)$thread['is_closed'] !== 0 || (int)$thread['is_dm'] !== 0
                    || !$this->hasMember($threadId, $inviter)
                    || !$this->eligibleInvitation($inviter, $accountId)
                    || $this->hasMember($threadId, $accountId)) {
                    $this->db->rollBack();
                    return false;
                }
                $members = $this->db->prepare('SELECT COUNT(*) FROM mucho_thread_members WHERE thread_id=?');
                $members->execute([$threadId]);
                if ((int)$members->fetchColumn() >= 32) {
                    $this->db->rollBack();
                    return false;
                }
                $join = $this->db->prepare('INSERT INTO mucho_thread_members (thread_id,account_id) VALUES (?,?)');
                $join->execute([$threadId,$accountId]);
                // A re-admitted member is no longer a former member.
                $former = $this->db->prepare('DELETE FROM mucho_thread_former_members WHERE thread_id=? AND account_id=?');
                $former->execute([$threadId,$accountId]);
            }

            $update = $this->db->prepare("UPDATE mucho_thread_invites SET status=?
                WHERE id=? AND thread_id=? AND invitee_account_id=? AND status='pending'");
            $update->execute([$accept?'accepted':'declined',$invitationId,$threadId,$accountId]);
            if ($update->rowCount() !== 1 || !$this->db->commit()) {
                throw new RuntimeException('Unable to commit invitation response');
            }
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    /** Resolve invitation by native thread ID, not by internal invite row ID. */
    public function respondThreadInvite(
        int $accountId, string $credential,
        int $threadId, bool $accept
    ): bool {
        $this->authorize($accountId, $credential);
        if ($threadId <= 0) {
            return false;
        }
        $stmt = $this->db->prepare(
            "SELECT id FROM mucho_thread_invites
             WHERE thread_id=:thread AND invitee_account_id=:account
               AND status='pending' LIMIT 1"
        );
        $stmt->execute(['thread'=>$threadId,'account'=>$accountId]);
        $inviteId = $stmt->fetchColumn();
        return $inviteId !== false && $this->respondInvite(
            $accountId, $credential, (int)$inviteId, $accept
        );
    }

    /** Owner-only deletion of one's own message, scoped to an active group. */
    public function deleteOwnMessage(int $accountId, string $credential, int $threadId, int $messageId): bool
    {
        $this->authorize($accountId, $credential);
        if ($threadId <= 0 || $messageId <= 0) {
            return false;
        }
        $this->db->beginTransaction();
        try {
            // A former member cannot mutate the conversation. Lock before
            // checking membership so a concurrent kick cannot invalidate it.
            if (!$this->lockThread($threadId) || !$this->hasMember($threadId, $accountId)) {
                $this->db->rollBack();
                return false;
            }
            $del = $this->db->prepare('DELETE FROM mucho_thread_messages
                WHERE id=? AND thread_id=? AND sender_account_id=?');
            $del->execute([$messageId,$threadId,$accountId]);
            if ($del->rowCount() !== 1) {
                $this->db->rollBack();
                return false;
            }
            if (!$this->db->commit()) {
                throw new RuntimeException('Unable to commit message deletion');
            }
            return true;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function send(
        int $accountId,
        string $credential,
        int $threadId,
        string $body
    ): bool {
        return $this->sendWithId($accountId, $credential, $threadId, $body) > 0;
    }

    /** Persist a message and return the actual ID required by GD 2.209. */
    public function sendWithId(
        int $accountId,
        string $credential,
        int $threadId,
        string $body
    ): int {
        $this->authorize($accountId, $credential);
        if (\MuchoCore\Moderation\Gd2209Restrictions::active(
            $this->db, $accountId, 'message'
        )) {
            return 0;
        }
        // Reject empty/whitespace-only bodies without altering user bytes.
        if (trim($body) === '' || preg_match('//u', $body) !== 1 || mb_strlen($body, 'UTF-8') > 4000 ||
            strlen($body) > 16000) {
            return 0;
        }

        $thread = $this->threadForMember($accountId, $threadId);
        if ($thread === null || (int)$thread['is_closed'] === 1) {
            return 0;
        }

        $this->db->beginTransaction();
        try {
            // Match start-new-thread's account-first lock order. The shared
            // sender rate limit must serialize even across distinct threads.
            $sender = $this->db->prepare(
                'SELECT account_id FROM accounts
                 WHERE account_id=:actor AND is_active=1 AND is_banned=0 FOR UPDATE'
            );
            $sender->execute(['actor'=>$accountId]);
            $active = $sender->fetchColumn() !== false;
            $sender->closeCursor();
            if (!$active || \MuchoCore\Moderation\Gd2209Restrictions::active(
                $this->db, $accountId, 'message'
            )) {
                $this->db->rollBack();
                return 0;
            }
            // Serialize against owner-side close/rename and member removals.
            $lock = $this->db->prepare(
                'SELECT t.is_closed FROM mucho_threads t
                 JOIN mucho_thread_members m ON m.thread_id=t.id
                 WHERE t.id=:thread AND m.account_id=:sender FOR UPDATE'
            );
            $lock->execute(['thread'=>$threadId,'sender'=>$accountId]);
            $closed = $lock->fetchColumn();
            if ($closed === false || (int)$closed !== 0) {
                $this->db->rollBack();
                return 0;
            }
            $rate = $this->db->prepare(
                'SELECT COUNT(*) FROM (
                    SELECT id FROM mucho_thread_messages
                    WHERE sender_account_id=:actor
                      AND created_at>UTC_TIMESTAMP()-INTERVAL 60 SECOND
                    LIMIT 20
                 ) AS recent_messages'
            );
            $rate->execute(['actor'=>$accountId]);
            if ((int)$rate->fetchColumn() >= 20) {
                $this->db->rollBack();
                return 0;
            }
            $stmt = $this->db->prepare(
                'INSERT INTO mucho_thread_messages (thread_id,sender_account_id,body)
                 VALUES (:thread,:sender,:body)'
            );
            $stmt->execute(['thread'=>$threadId,'sender'=>$accountId,'body'=>$body]);
            $messageId = (int)$this->db->lastInsertId();
            if ($messageId <= 0) {
                throw new RuntimeException('Message not persisted');
            }
            $touch = $this->db->prepare(
                'UPDATE mucho_threads SET updated_at=UTC_TIMESTAMP() WHERE id=:thread'
            );
            $touch->execute(['thread'=>$threadId]);
            // UPDATE rowCount can be zero when the timestamp has not changed.
            if (!$this->db->commit()) {
                throw new RuntimeException('Unable to commit thread message');
            }
            return $messageId;
        } catch (Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }


    /**
     * Private 2.209 thread view. The caller MUST be an active member.
     * Page-window cursor support: beforeID and afterID, not aroundID yet.
     * All rows are read only after server-side account authentication.
     *
     * @return array{thread:array<string,mixed>,messages:array,members:array,invites:array}
     */
    public function nativeSnapshot(
        int $accountId, string $credential, int $threadId,
        int $before = 0, int $after = 0, int $around = 0
    ): array {
        $this->authorize($accountId, $credential);
        $thread = $this->threadForMember($accountId, $threadId);
        if ($thread === null || $before < 0 || $after < 0 || $around < 0 ||
            (int)($before > 0) + (int)($after > 0) + (int)($around > 0) > 1) {
            throw new RuntimeException('Invalid thread cursor or access denied');
        }

        $args = ['thread'=>$threadId,
            'viewer'=>$accountId];
        $select = 'SELECT m.id,m.thread_id,m.sender_account_id,m.body,
                          m.created_at,UNIX_TIMESTAMP(m.created_at) AS created_epoch,a.username
                   FROM mucho_thread_messages m
                   JOIN accounts a ON a.account_id=m.sender_account_id
                   JOIN mucho_thread_members viewer ON viewer.thread_id=m.thread_id AND viewer.account_id=:viewer
                   WHERE m.thread_id=:thread AND m.id>viewer.last_cleared_message_id';

        if ($around > 0) {
            $args['cursor'] = $around;
            // Center on the requested message and include newer context.
            // Clamp the window to at most 50 persisted messages.
            $older = $this->db->prepare(
                $select . ' AND m.id<=:cursor ORDER BY m.id DESC LIMIT 25'
            );
            $older->execute($args);
            $newer = $this->db->prepare(
                $select . ' AND m.id>:cursor ORDER BY m.id ASC LIMIT 25'
            );
            $newer->execute($args);
            $messages = array_merge(
                array_reverse($older->fetchAll(PDO::FETCH_ASSOC)),
                $newer->fetchAll(PDO::FETCH_ASSOC)
            );
        } else {
            $filter = '';
            if ($before > 0) {
                $filter = ' AND m.id<:cursor';
                $args['cursor'] = $before;
            } elseif ($after > 0) {
                $filter = ' AND m.id>:cursor';
                $args['cursor'] = $after;
            }
            $order = $after > 0 ? 'ASC' : 'DESC';
            $stmt = $this->db->prepare($select . $filter . ' ORDER BY m.id ' . $order . ' LIMIT 50');
            $stmt->execute($args);
            $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if ($after === 0) {
                $messages = array_reverse($messages);
            }
        }

        // Native metadata field 6 tells the client when "Show Earlier"
        // should be available. Never hide history if older rows exist.
        $hasOlder = false;
        if ($messages !== []) {
            $lowest = (int)$messages[0]['id'];
            $olderCheck = $this->db->prepare(
                'SELECT 1 FROM mucho_thread_messages m
                 JOIN mucho_thread_members viewer ON viewer.thread_id=m.thread_id AND viewer.account_id=:viewer
                 WHERE m.thread_id=:thread AND m.id>viewer.last_cleared_message_id AND m.id<:lowest LIMIT 1'
            );
            $olderCheck->execute([
                'thread'=>$threadId,
                'viewer'=>$accountId,
                'lowest'=>$lowest
            ]);
            $hasOlder = $olderCheck->fetchColumn() !== false;
        }
        $thread['has_older_messages'] = $hasOlder ? 1 : 0;

        $stmt = $this->db->prepare(
            'SELECT m.account_id,a.username,p.user_id,p.cube,p.color1,
                    p.color2,p.special
             FROM mucho_thread_members m
             JOIN accounts a ON a.account_id=m.account_id
             LEFT JOIN profiles p ON p.account_id=a.account_id
             WHERE m.thread_id=:thread
             ORDER BY m.joined_at ASC,m.account_id ASC LIMIT 32'
        );
        $stmt->execute(['thread'=>$threadId]);
        $members = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $stmt = $this->db->prepare(
            "SELECT i.id,i.inviter_account_id,i.invitee_account_id,a.username,
                    p.user_id,p.cube,p.color1,p.color2,p.special
             FROM mucho_thread_invites i
             JOIN accounts a ON a.account_id=i.invitee_account_id
             LEFT JOIN profiles p ON p.account_id=i.invitee_account_id
             WHERE i.thread_id=:thread AND i.status='pending'
             ORDER BY i.id DESC LIMIT 32"
        );
        $stmt->execute(['thread'=>$threadId]);
        $pending = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $current = $this->threadForMember($accountId, $threadId);
        if (!$current || (int)$current['last_cleared_message_id'] !== (int)$thread['last_cleared_message_id']) {
            throw new RuntimeException('Thread visibility changed');
        }
        return [
            'thread'=>$thread, 'messages'=>$messages,
            'members'=>$members, 'invites'=>$pending
        ];
    }


    /**
     * Native 2.209 thread listing with its proper 10-per-page envelope.
     * MuchoCore currently stores group threads only; DM-only filter returns
     * zero results rather than pretending a group is a DM.
     */
    public function nativeThreads(
        int $accountId, string $credential, int $page, int $filter,
        string $userFilter = ''
    ): array {
        $this->authorize($accountId, $credential);
        if ($page < 0 || $page > 1000 || !in_array($filter, [0,1,2], true)) {
            throw new RuntimeException('Invalid thread filter');
        }
        $offset = $page * 10;
        $extra = [];
        $targetSql = '';
        if ($userFilter !== '') {
            if (strlen($userFilter) > 300 ||
                !preg_match('/^[1-9][0-9]*(?:,[1-9][0-9]*){0,30}$/D', $userFilter)) {
                throw new RuntimeException('Invalid thread user filter');
            }
            $ids = array_values(array_unique(array_map('intval', explode(',', $userFilter))));
            $binds = [];
            foreach ($ids as $i => $id) {
                if ($id <= 0) {
                    throw new RuntimeException('Invalid user account');
                }
                $key = 'user_filter_' . $i;
                $binds[] = ':' . $key;
                $extra[$key] = $id;
            }
            $targetSql = ' AND EXISTS (
              SELECT 1 FROM mucho_thread_members fm
              WHERE fm.thread_id=t.id
                AND fm.account_id IN (' . implode(',', $binds) . ')
            )';
        }
        $invites = $this->db->prepare(
            "SELECT COUNT(*) FROM mucho_thread_invites i
             JOIN mucho_threads t ON t.id=i.thread_id
             WHERE i.invitee_account_id=:actor AND i.status='pending'
               AND t.is_closed=0"
        );
        $invites->execute(['actor'=>$accountId]);
        $inviteCount = (int)$invites->fetchColumn();
        $filterSql = $filter === 1 ? ' AND t.is_dm=1'
            : ($filter === 2 ? ' AND t.is_dm=0' : '');
        $where = 'm.account_id=:actor' . $filterSql . $targetSql;

        $count = $this->db->prepare(
            'SELECT COUNT(*) FROM mucho_threads t
             JOIN mucho_thread_members m ON m.thread_id=t.id
             WHERE ' . $where
        );
        $count->execute(array_merge(['actor'=>$accountId], $extra));
        $total = (int)$count->fetchColumn();

        $sql = 'SELECT
                t.id,t.title,t.description,t.emote,t.is_dm,
                t.owner_account_id,t.is_closed,t.updated_at,
                m.is_muted,m.is_pinned,
                (SELECT COUNT(*) FROM mucho_thread_members mt
                 WHERE mt.thread_id=t.id) AS member_count,
                (SELECT COUNT(*) FROM mucho_thread_messages un
                 WHERE un.thread_id=t.id
                   AND un.id>GREATEST(m.last_read_message_id,m.last_cleared_message_id)
                   AND un.sender_account_id<>:actor_unread) AS unread_count,
                lm.sender_account_id AS last_sender,
                UNIX_TIMESTAMP(lm.created_at) AS last_timestamp,
                sa.username AS last_username,
                peer.account_id AS peer_account_id,
                peer.username AS peer_username,
                pp.cube AS peer_cube,pp.color1 AS peer_color1,
                pp.color2 AS peer_color2,pp.special AS peer_special
            FROM mucho_threads t
            JOIN mucho_thread_members m ON m.thread_id=t.id
            LEFT JOIN mucho_thread_messages lm ON lm.id=(
                SELECT latest.id FROM mucho_thread_messages latest
                WHERE latest.thread_id=t.id AND latest.id>m.last_cleared_message_id
                ORDER BY latest.id DESC LIMIT 1
            )
            LEFT JOIN accounts sa ON sa.account_id=lm.sender_account_id
            LEFT JOIN accounts peer ON peer.account_id=(
              CASE WHEN t.dm_low=:actor_peer THEN t.dm_high ELSE t.dm_low END
            ) AND t.is_dm=1
            LEFT JOIN profiles pp ON pp.account_id=peer.account_id
            WHERE ' . $where .
            ' ORDER BY m.is_pinned DESC,t.updated_at DESC,t.id DESC LIMIT 10 OFFSET ' . $offset;
        $stmt = $this->db->prepare($sql);
        $stmt->execute(array_merge(
            ['actor'=>$accountId,'actor_peer'=>$accountId,'actor_unread'=>$accountId], $extra
        ));
        return [
            'rows'=>$stmt->fetchAll(PDO::FETCH_ASSOC),
            'total'=>$total, 'offset'=>$offset, 'invites'=>$inviteCount
        ];
    }

    /** A member or an invited player may view the member roster. */
    /** Active membership or a currently valid invitation permits roster preview. */
    private function canViewRoster(int $accountId, int $threadId): bool
    {
        if ($this->threadForMember($accountId,$threadId) !== null) {
            return true;
        }
        $q = $this->db->prepare("SELECT 1 FROM mucho_thread_invites i
            JOIN mucho_threads t ON t.id=i.thread_id
            JOIN mucho_thread_members m ON m.thread_id=i.thread_id AND m.account_id=i.inviter_account_id
            JOIN accounts a ON a.account_id=i.inviter_account_id
            WHERE i.thread_id=? AND i.invitee_account_id=? AND i.status='pending'
              AND t.is_closed=0 AND t.is_dm=0 AND a.is_active=1 AND a.is_banned=0
              AND NOT EXISTS (SELECT 1 FROM blocks b
                WHERE (b.account_id=i.inviter_account_id AND b.blocked_account_id=i.invitee_account_id)
                   OR (b.account_id=i.invitee_account_id AND b.blocked_account_id=i.inviter_account_id))
            LIMIT 1");
        $q->execute([$threadId,$accountId]);
        return $q->fetchColumn() !== false;
    }

    public function nativeMemberView(
        int $accountId, string $credential, int $threadId
    ): array {
        $this->authorize($accountId,$credential);
        if (!$this->canViewRoster($accountId,$threadId)) {
            throw new RuntimeException('Private member roster');
        }
        $members = $this->db->prepare(
            'SELECT m.account_id,a.username,p.user_id,p.cube,p.color1,
                    p.color2,p.special
             FROM mucho_thread_members m JOIN accounts a
                 ON a.account_id=m.account_id
             LEFT JOIN profiles p ON p.account_id=a.account_id
             WHERE m.thread_id=:thread
             ORDER BY m.joined_at ASC,m.account_id ASC LIMIT 32'
        );
        $members->execute(['thread'=>$threadId]);
        $invites = $this->db->prepare(
            "SELECT i.id,i.invitee_account_id,i.inviter_account_id,a.username,
                    p.user_id,p.cube,p.color1,p.color2,p.special
             FROM mucho_thread_invites i
             JOIN accounts a ON a.account_id=i.invitee_account_id
             LEFT JOIN profiles p ON p.account_id=i.invitee_account_id
             WHERE i.thread_id=:thread AND i.status='pending'
             ORDER BY i.id DESC LIMIT 32"
        );
        $invites->execute(['thread'=>$threadId]);
        $memberRows = $members->fetchAll(PDO::FETCH_ASSOC);
        $inviteRows = $invites->fetchAll(PDO::FETCH_ASSOC);
        if (!$this->canViewRoster($accountId,$threadId)) {
            throw new RuntimeException('Roster visibility changed');
        }
        return ['members'=>$memberRows,'invites'=>$inviteRows];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function threads(int $accountId, string $credential, int $page): array
    {
        $this->authorize($accountId, $credential);
        $offset = max(0, min($page, 1000)) * 20;
        $stmt = $this->db->prepare(
            "SELECT t.id,t.title,t.owner_account_id,t.is_closed,t.updated_at
             FROM mucho_threads t
             INNER JOIN mucho_thread_members m ON m.thread_id=t.id
             WHERE m.account_id=:account
             ORDER BY t.updated_at DESC,t.id DESC LIMIT 20 OFFSET {$offset}"
        );
        $stmt->execute(['account'=>$accountId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function messages(int $accountId, string $credential, int $threadId, int $page): array
    {
        $this->authorize($accountId, $credential);
        $offset = max(0, min($page, 1000)) * 20;
        $stmt = $this->db->prepare(
            "SELECT m.id,m.thread_id,m.sender_account_id,m.body,m.created_at,a.username
             FROM mucho_thread_messages m
             JOIN accounts a ON a.account_id=m.sender_account_id
             JOIN mucho_thread_members viewer ON viewer.thread_id=m.thread_id AND viewer.account_id=:viewer
             WHERE m.thread_id=:thread AND m.id>viewer.last_cleared_message_id
             ORDER BY m.id DESC LIMIT 20 OFFSET {$offset}"
        );
        $stmt->execute(['thread'=>$threadId,
            'viewer'=>$accountId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function members(int $accountId, string $credential, int $threadId): array
    {
        $this->authorize($accountId, $credential);
        if (!$this->threadForMember($accountId, $threadId)) {
            return [];
        }
        $stmt = $this->db->prepare(
            'SELECT m.account_id,a.username,p.user_id,p.cube,p.color1,p.color2,p.special
             FROM mucho_thread_members m
             JOIN accounts a ON a.account_id=m.account_id
             LEFT JOIN profiles p ON p.account_id=a.account_id
             WHERE m.thread_id=:thread ORDER BY m.joined_at ASC,m.account_id ASC LIMIT 32'
        );
        $stmt->execute(['thread'=>$threadId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function invites(int $accountId, string $credential): array
    {
        $this->authorize($accountId, $credential);
        $stmt = $this->db->prepare(
            "SELECT i.id,i.thread_id,i.inviter_account_id,
                    t.title,t.description,t.emote,t.is_dm,
                    i.created_at,UNIX_TIMESTAMP(i.created_at) AS created_epoch,
                    a.username AS inviter_username,
                    p.cube AS inviter_cube,p.color1 AS inviter_color1,
                    p.color2 AS inviter_color2,p.special AS inviter_special
             FROM mucho_thread_invites i
             JOIN mucho_threads t ON t.id=i.thread_id
             JOIN accounts a ON a.account_id=i.inviter_account_id
             LEFT JOIN profiles p ON p.account_id=i.inviter_account_id
             WHERE i.invitee_account_id=:account AND i.status='pending'
               AND t.is_closed=0
             ORDER BY i.id DESC LIMIT 50"
        );
        $stmt->execute(['account'=>$accountId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Native GD 2.209 search: Base64 query is decoded at HTTP boundary.
     * beforeID is a message-ID cursor. Report real remaining 20-item pages.
     *
     * @return array{rows:array,remaining:int}
     */
    public function nativeSearch(
        int $accountId, string $credential, int $threadId,
        string $term, int $beforeId
    ): array {
        $this->authorize($accountId,$credential);
        if ($beforeId < 0
            || !$this->threadForMember($accountId,$threadId)) {
            throw new RuntimeException('Thread search access denied');
        }
        $term = trim($term);
        if (preg_match('//u', $term) !== 1 || mb_strlen($term,'UTF-8') < 2 || mb_strlen($term,'UTF-8') > 120) {
            throw new RuntimeException('Invalid search query');
        }
        $needle = '%' . strtr($term, ['!'=>'!!','%'=>'!%','_'=>'!_']) . '%';
        $condition = $beforeId > 0 ? ' AND m.id < :before' : '';
        $args = ['thread'=>$threadId,'needle'=>$needle,
            'viewer'=>$accountId];
        if ($beforeId > 0) {
            $args['before'] = $beforeId;
        }
        $count = $this->db->prepare(
            'SELECT COUNT(*) FROM mucho_thread_messages m
             JOIN accounts a ON a.account_id=m.sender_account_id
             JOIN mucho_thread_members viewer ON viewer.thread_id=m.thread_id AND viewer.account_id=:viewer
             WHERE m.thread_id=:thread AND m.id>viewer.last_cleared_message_id AND m.body LIKE :needle ESCAPE \'!\'' . $condition
        );
        $count->execute($args);
        $total = (int)$count->fetchColumn();

        $rows = $this->db->prepare(
            'SELECT m.id,m.thread_id,m.sender_account_id,m.body,m.created_at,
                    UNIX_TIMESTAMP(m.created_at) AS created_epoch,
                    a.username
             FROM mucho_thread_messages m
             JOIN accounts a ON a.account_id=m.sender_account_id
             JOIN mucho_thread_members viewer ON viewer.thread_id=m.thread_id AND viewer.account_id=:viewer
             WHERE m.thread_id=:thread AND m.id>viewer.last_cleared_message_id AND m.body LIKE :needle ESCAPE \'!\'' . $condition .
            ' ORDER BY m.id DESC LIMIT 20'
        );
        $rows->execute($args);
        return [
            'rows'=>$rows->fetchAll(PDO::FETCH_ASSOC),
            'remaining'=>max(0,(int)ceil($total / 20)-1),
        ];
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function search(
        int $accountId,
        string $credential,
        int $threadId,
        string $term,
        int $page
    ): array {
        $this->authorize($accountId, $credential);
        $term = trim($term);
        if (preg_match('//u', $term) !== 1 || mb_strlen($term, 'UTF-8') < 2 || mb_strlen($term, 'UTF-8') > 120) {
            return [];
        }
        $escaped = strtr($term, ['!'=>'!!','%'=>'!%','_'=>'!_']);
        $offset = max(0, min($page, 1000)) * 20;
        $stmt = $this->db->prepare(
            "SELECT m.id,m.thread_id,m.sender_account_id,m.body,m.created_at,a.username
             FROM mucho_thread_messages m
             JOIN accounts a ON a.account_id=m.sender_account_id
             JOIN mucho_thread_members viewer ON viewer.thread_id=m.thread_id AND viewer.account_id=:viewer
             WHERE m.thread_id=:thread AND m.id>viewer.last_cleared_message_id AND m.body LIKE :needle ESCAPE '!'
             ORDER BY m.id DESC LIMIT 20 OFFSET {$offset}"
        );
        $stmt->execute([
            'thread'=>$threadId,
            'viewer'=>$accountId,
            'needle'=>'%'.$escaped.'%'
        ]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
