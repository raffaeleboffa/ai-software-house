-- Revisori, QA e sicurezza producono elenchi lunghi: 3072 token di output erano spesso troppo pochi.
-- Si aggiornano solo i valori ancora al predefinito precedente (le personalizzazioni restano).
UPDATE agent_configurations c
JOIN agents a ON a.id = c.agent_id
JOIN agent_roles r ON r.id = a.role_id
SET c.max_output_tokens = 6144
WHERE r.slug IN ('code_reviewer', 'qa_engineer', 'security_engineer') AND c.max_output_tokens = 3072;
