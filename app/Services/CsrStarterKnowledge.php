<?php
namespace App\Services;

/**
 * Starter knowledge for the CSR Agent. EVERY statement below is taken from this repository's own documentation or behaviour
 * (the `source` names the file or code it comes from). Nothing about prices, plans, company history, opening hours or contact
 * details is written here because the repository does not state them: those topics stay open until the owner supplies them.
 *
 * Importing creates DRAFTS only. A draft is never shown to a customer until a second administrator approves it.
 */
final class CsrStarterKnowledge
{
    /** topic => label, and what only the owner can provide */
    public const TOPICS = [
        'malik_solution'       => ['Malik Solution', 'Company description, services, address / city, working hours.'],
        'unified_inbox'        => ['Unified Inbox', 'Customer-facing description of plans or onboarding, if any.'],
        'eduportal'            => ['EduPortal', 'What EduPortal is for customers, who it is for, how to get access.'],
        'whatsapp'             => ['WhatsApp integration', 'Which numbers customers should message for which service.'],
        'account_login'        => ['Account and login support', 'Who customers contact to reset a login, and the verification steps staff require.'],
        'troubleshooting'      => ['Common troubleshooting', 'The real problems customers report most often and their approved fixes.'],
        'billing'              => ['Billing and subscription', 'Plans, prices, billing cycle, invoices, refunds and who handles them. Nothing about this exists in the code.'],
        'technical_procedures' => ['Technical support procedures', 'Support tiers, response targets, what to collect from a customer (screenshots, error text).'],
        'escalation'           => ['Human support contact and escalation policy', 'Support phone / WhatsApp / e-mail, support hours, who handles urgent cases, response promises.'],
    ];

    /** @return list<array{topic:string,category:string,title:string,keywords:string,body:string,source:string}> */
    public static function drafts(): array
    {
        $e = fn(string $topic, string $cat, string $title, string $kw, string $body, string $src) => compact('topic', 'cat', 'title', 'kw', 'body') + ['source' => $src, 'category' => $cat, 'keywords' => $kw];
        return [
            $e('unified_inbox', 'software', 'What the Unified Inbox is', 'unified inbox shared inbox whatsapp team agents numbers',
                'The Unified Inbox is Malik Solution\'s shared WhatsApp inbox. A team answers customers on several WhatsApp business numbers from one place. A chat can be assigned to a team member, and internal notes written by the team are never sent to the customer.', 'starter:README.md#modules'),
            $e('whatsapp', 'software', 'Why a normal reply is not possible after 24 hours', '24 hours window reply template cannot send message expired',
                'WhatsApp only allows a free-text reply within 24 hours of the customer\'s last message. After that, the team can write to the customer only with an approved WhatsApp message template. When the customer writes again, normal replies work again.', 'starter:README.md#how-it-works'),
            $e('whatsapp', 'software', 'Automatic replies', 'automatic reply welcome away keyword auto reply bot',
                'Some answers are sent automatically (a welcome message, an away message outside business hours, or an answer to a keyword). They are real WhatsApp messages and are marked "Automatic reply" in the chat. A team member can always take over the chat.', 'starter:README.md#modules'),
            $e('whatsapp', 'software', 'What a customer can send on WhatsApp', 'send photo image document voice note video location contact',
                'The inbox receives text, images, documents, voice notes, video, locations, contacts and interactive replies from customers.', 'starter:README.md#how-it-works'),
            $e('eduportal', 'software', 'EduPortal leads in the Unified Inbox', 'eduportal lead contact import sync integration',
                'Leads from EduPortal can be imported into the Unified Inbox as contacts. Importing only creates or updates contacts: it does not start a chat and does not send any message. A person who already exists as a contact is matched, not duplicated.', 'starter:docs/EDUPORTAL.md'),
            $e('eduportal', 'software', 'How often EduPortal leads are synced', 'eduportal sync how often automatic webhook real time new lead',
                'When automatic sync is switched on, the Unified Inbox checks EduPortal for changed leads about every 5 minutes. EduPortal can also send new and updated leads immediately through a signed webhook.', 'starter:docs/EDUPORTAL.md'),
            $e('account_login', 'troubleshooting', 'Who creates a login account', 'create account login sign up new user register access',
                'There is no default or public sign-up account. A team member\'s account is created by an administrator of the Unified Inbox (Agents & Teams), who also decides which WhatsApp numbers that person may use.', 'starter:README.md#setup'),
            $e('account_login', 'troubleshooting', 'Too many failed sign-in attempts', 'login blocked locked too many attempts cannot sign in wrong password wait',
                'After 5 failed sign-in attempts for an account within 15 minutes, further attempts are blocked for a few minutes and the page shows how long to wait. Wait, then try again with the correct password.', 'starter:app/Controllers/AuthController.php (WINDOW_MIN, MAX_PER_EMAIL)'),
            $e('account_login', 'troubleshooting', 'Changing or resetting a password', 'change password reset forgot password new password',
                'A signed-in user can change their own password in Settings. There is no self-service "forgot password" page: an administrator sets a new temporary password, and the user must choose their own at the next sign-in.', 'starter:routes/web.php (/settings/password), app/Controllers/AgentController.php'),
            $e('troubleshooting', 'troubleshooting', 'A new message does not appear', 'message not showing not updating refresh new message delay inbox',
                'The inbox refreshes by itself every few seconds (the chat list about every 5 seconds, an open chat about every 3 seconds), but not while the browser tab is hidden. Keep the tab open, or reload the page if a message is still missing.', 'starter:README.md#how-it-works'),
            $e('troubleshooting', 'troubleshooting', 'A team member cannot see a chat', 'cannot see chat missing conversation agent access number assigned',
                'A team member sees only chats on the WhatsApp numbers they have been given access to. Unless "agents can see unassigned chats" is switched on, they see only chats assigned to them. An administrator can change both.', 'starter:resources/views/automation/index.php'),
            $e('technical_procedures', 'policy', 'When the assistant hands over to a person', 'human agent talk to person escalate complaint support staff handover',
                'When the assistant has no approved answer, or the customer asks for a person, it says so, hands the chat to the support team and stops sending automatic AI replies in that chat until a team member resumes them.', 'starter:app/Services/N8nActionService.php (escalate)'),
        ];
    }
}
