<?php
namespace App\Controllers;

use App\Services\HandoverService as H;

/** The handover queue: conversations the AI passed to the support team. Visibility follows the inbox rules (number access, assigned chats). */
class HandoverController
{
    public function index(): void
    {
        $me = (int)auth_user()['id'];
        $tab = in_array(input('tab'), ['open', 'queued', 'mine', 'closed'], true) ? (string)input('tab') : 'open';
        view('handover/index', [
            'title' => 'Human handover', 'active' => 'handover', 'tab' => $tab, 'ready' => H::ready(), 'rows' => H::listFor($tab, $me),
            'counts' => H::counts($me), 'reasons' => H::REASONS, 'me' => $me,
            'canResumeAny' => can('agents.monitor') || can('automation.manage'),
        ]);
    }

    public function claim(): void
    {
        [$code, $body] = H::claim((int)input('id'), (int)auth_user()['id']);
        $this->answer($code, $body, 'You now have this chat. The AI stays paused.');
    }

    public function resume(): void
    {
        [$code, $body] = H::resume((int)input('id'), (int)auth_user()['id'], input('confirm') === '1', input('note') !== null ? (string)input('note') : null);
        $this->answer($code, $body, 'The AI assistant answers this chat again. The handover is closed.');
    }

    private function answer(int $code, array $body, string $okMsg): void
    {
        if (is_ajax()) json_out($body, $code);
        flash($code === 200 ? 'success' : 'danger', $code === 200 ? $okMsg : (string)($body['error'] ?? 'Not possible.'));
        redirect('/handover');
    }
}
