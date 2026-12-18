<?php
namespace App\Controllers;

use App\Services\AuditService;
use App\Services\CsrAgentService;
use App\Services\SelfApprovalException;

/** AI Employees → CSR Agent: the approved knowledge the assistant may answer from, and how its answers are going. Administrators only (automation.manage). */
class CsrAgentController
{
    public function index(): void
    {
        $ready = CsrAgentService::ready();
        $edit = $ready && (int)input('edit') > 0 ? CsrAgentService::find((int)input('edit')) : null;
        view('ai/csr_agent', ['title' => 'CSR Agent · AI Employees', 'active' => 'ai', 'ready' => $ready, 'items' => $ready ? CsrAgentService::knowledge() : [],
            'summary' => CsrAgentService::summary(7), 'coverage' => CsrAgentService::coverage(), 'topicReady' => CsrAgentService::topicReady(), 'edit' => $edit, 'me' => (int)(auth_user()['id'] ?? 0)]);
    }

    public function save(): void
    {
        $id = (int)input('id') ?: null;
        try {
            $new = CsrAgentService::save($id, ['title' => input('title'), 'body' => input('body'), 'keywords' => input('keywords'), 'category' => input('category'), 'lang' => input('lang'), 'source_ref' => input('source_ref'), 'topic' => input('topic')], (int)auth_user()['id']);
            flash('success', $id ? 'Saved. If this entry was approved it is a draft again until a different administrator approves it.' : 'Draft saved. A different administrator must approve it before the assistant can use it.');
            redirect('/ai-employees/csr');
        } catch (\InvalidArgumentException $e) {
            flash('danger', $e->getMessage()); redirect('/ai-employees/csr' . ($id ? '?edit=' . $id : ''));
        }
    }

    public function approve(): void
    {
        try { CsrAgentService::approve((int)input('id'), (int)auth_user()['id']); flash('success', 'Approved. The assistant can now use this entry.'); }
        catch (SelfApprovalException $e) { flash('danger', $e->getMessage()); http_response_code(403); $this->index(); return; }   // 403 (a redirect would turn it into 302)
        catch (\InvalidArgumentException $e) { flash('danger', $e->getMessage()); }
        redirect('/ai-employees/csr');
    }

    public function starter(): void
    {
        try {
            $n = CsrAgentService::importStarter((int)auth_user()['id']);
            flash($n ? 'success' : 'info', $n ? "$n starter draft(s) added. They are NOT live: another administrator must read and approve each one." : 'The starter drafts are already there.');
        } catch (\InvalidArgumentException $e) { flash('danger', $e->getMessage()); }
        redirect('/ai-employees/csr');
    }

    public function archive(): void
    {
        try { CsrAgentService::archive((int)input('id'), (int)auth_user()['id']); flash('success', 'Archived. The assistant no longer uses it.'); }
        catch (\InvalidArgumentException $e) { flash('danger', $e->getMessage()); }
        redirect('/ai-employees/csr');
    }
}
