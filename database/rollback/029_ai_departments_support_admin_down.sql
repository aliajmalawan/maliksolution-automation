-- Rollback of 029_ai_departments_support_admin: removes each of the two departments, but only if no AI employee has been placed in it.
DELETE FROM ai_departments WHERE slug IN ('technical-support','general-administration')
  AND NOT EXISTS (SELECT 1 FROM ai_agents a WHERE a.department = ai_departments.name);
DELETE FROM migrations WHERE name='029_ai_departments_support_admin.php' AND NOT EXISTS (SELECT 1 FROM ai_departments WHERE slug IN ('technical-support','general-administration'));
