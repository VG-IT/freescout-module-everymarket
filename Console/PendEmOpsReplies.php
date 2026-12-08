<?php

namespace Modules\Everymarket\Console;

use App\Conversation;
use App\Mailbox;
use App\Thread;
use App\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Set to Pending the active conversations whose latest message is a reply
 * sent from EM Ops (the seller reply user's message, followed by its
 * "... from EM Ops" audit note).
 *
 * Before reply() set the status, a reply sent from EM Ops left the
 * conversation active, so FreeScout kept counting it as needing a reply
 * while EM Ops listed it as waiting on the customer (about 850 on
 * 2026-12-07). Replies typed in FreeScout are left alone: there the agent
 * chose the status.
 */
class PendEmOpsReplies extends Command
{
    protected $signature = 'everymarket:pend-emops-replies
        {--dry-run : List what would change without saving}';

    protected $description = 'Set active conversations whose latest message was sent from EM Ops to Pending';

    public function handle()
    {
        $user = User::find((int) config('everymarket.seller_reply_user_id'));
        if (!$user) {
            $this->error('The seller reply user (EM_SELLER_REPLY_USER_ID) was not found.');
            return 1;
        }

        $dry_run = (bool) $this->option('dry-run');
        $checked = 0;
        $changed = 0;
        $failed = 0;
        $mailbox_ids = [];

        Conversation::where('state', Conversation::STATE_PUBLISHED)
            ->where('status', Conversation::STATUS_ACTIVE)
            ->chunkById(200, function ($conversations) use ($user, $dry_run, &$checked, &$changed, &$failed, &$mailbox_ids) {
                foreach ($conversations as $conversation) {
                    $checked++;
                    if (!$this->lastMessageSentFromEmOps($conversation, $user)) {
                        continue;
                    }

                    $this->line('Conversation #'.$conversation->number.' ('.$conversation->id.'): active -> pending');
                    if ($dry_run) {
                        $changed++;
                        continue;
                    }

                    if ($this->setPending($conversation, $user)) {
                        $changed++;
                        $mailbox_ids[$conversation->mailbox_id] = true;
                    } else {
                        $failed++;
                    }
                }
            });

        // Once per mailbox, not per conversation.
        foreach (array_keys($mailbox_ids) as $mailbox_id) {
            try {
                optional(Mailbox::find($mailbox_id))->updateFoldersCounters();
            } catch (\Throwable $e) {
                $this->error('Could not refresh the folder counters of mailbox '.$mailbox_id.': '.$e->getMessage());
            }
        }

        $this->info('Checked '.$checked.' active conversations. '
            .($dry_run ? 'Would set ' : 'Set ').$changed.' to pending'
            .($failed ? ', '.$failed.' failed' : '')
            .($dry_run ? ' (dry run - nothing saved).' : '.'));

        return $failed ? 1 : 0;
    }

    /**
     * The latest customer or support message is the seller reply user's, and
     * the audit note reply() and store() add after it is there. Notes and
     * line items do not count as messages.
     */
    protected function lastMessageSentFromEmOps(Conversation $conversation, User $user): bool
    {
        $last = Thread::where('conversation_id', $conversation->id)
            ->whereIn('type', [Thread::TYPE_CUSTOMER, Thread::TYPE_MESSAGE])
            ->where('state', Thread::STATE_PUBLISHED)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();
        if (!$last || (int) $last->type !== Thread::TYPE_MESSAGE || (int) $last->created_by_user_id !== (int) $user->id) {
            return false;
        }

        return Thread::where('conversation_id', $conversation->id)
            ->where('type', Thread::TYPE_NOTE)
            ->where('created_by_user_id', $user->id)
            ->where('id', '>', $last->id)
            ->where('body', 'like', '%from EM Ops%')
            ->exists();
    }

    /**
     * changeStatus() saves the status, then adds the "marked as Pending" line
     * item and runs follow-ups that can throw after the status is stored. A
     * stored status is success (as ConversationsApiController's
     * changeStatusOrKeep()).
     */
    protected function setPending(Conversation $conversation, User $user): bool
    {
        try {
            $conversation->changeStatus(Conversation::STATUS_PENDING, $user);
            return true;
        } catch (\Throwable $e) {
            $stored = DB::table('conversations')->where('id', $conversation->id)->value('status');
            if ((int) $stored === (int) Conversation::STATUS_PENDING) {
                return true;
            }
            $this->error('Conversation '.$conversation->id.': '.$e->getMessage());
            return false;
        }
    }
}
