<?php
/**
 * 029 — two more AI departments: Technical Support and General Administration.
 *
 * Only DEPARTMENT rows (same table, same columns and conventions as the five seeded by 019). No AI employee is created: a department with no
 * enabled employee is shown as Planned, and the Command Center puts tasks for it in "Pending assignment" until an employee with matching
 * capabilities is hired and enabled (it never hands the work to an employee of another department).
 *
 * Idempotent (INSERT IGNORE on the unique slug / name); existing rows, including their sort order, are never changed.
 * Rollback: database/rollback/029_ai_departments_support_admin_down.sql
 */
return static function (PDO $pdo): void {
    $d = $pdo->prepare('INSERT IGNORE INTO ai_departments (slug,name,description,icon,color,requires,sort,created_at) VALUES (?,?,?,?,?,?,?,NOW())');
    foreach ([
        ['technical-support', 'Technical Support', 'Troubleshooting, setup help and incident triage for customers and staff.', 'fa-screwdriver-wrench', '#0D9488', null, 15],
        ['general-administration', 'General Administration', 'Scheduling, documents, reports, invoices and other office work.', 'fa-building-user', '#64748B', null, 60],
    ] as $row) $d->execute($row);
};
