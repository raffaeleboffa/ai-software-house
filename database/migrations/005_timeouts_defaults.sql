-- Il timeout del provider ora e' il tempo massimo senza dati ricevuti (streaming): 300 s di default.
UPDATE api_providers SET request_timeout_s = 300 WHERE request_timeout_s = 120;
ALTER TABLE api_providers ALTER COLUMN request_timeout_s SET DEFAULT 300;

-- Il Project Manager produce piani JSON lunghi: 2048 token di output erano troppo pochi.
UPDATE agent_configurations c
JOIN agents a ON a.id = c.agent_id
JOIN agent_roles r ON r.id = a.role_id
SET c.max_output_tokens = 4096
WHERE r.slug = 'project_manager' AND c.max_output_tokens = 2048;
