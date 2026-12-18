-- Rollback of 032_csr_knowledge_topics: removes the topic column (knowledge entries themselves are kept). Run BEFORE the 030 rollback.
ALTER TABLE `csr_knowledge` DROP KEY `idx_csr_kn_topic`, DROP COLUMN `topic`;
DELETE FROM migrations WHERE name='032_csr_knowledge_topics.php';
