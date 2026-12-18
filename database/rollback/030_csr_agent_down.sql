-- Rollback of 030_csr_agent: deletes the CSR knowledge base and the interaction log. Conversations and messages are not touched.
DROP TABLE IF EXISTS `csr_interactions`;
DROP TABLE IF EXISTS `csr_knowledge`;
DELETE FROM migrations WHERE name='030_csr_agent.php';
