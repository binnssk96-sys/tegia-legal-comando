-- 15/12/2026: enlace a la carpeta de Google Drive de cada cliente y de cada caso.
-- Los documentos se quedan en Drive (no se copian al servidor); el panel solo guarda el enlace.
ALTER TABLE clientes ADD COLUMN carpeta_drive VARCHAR(300) NULL;
ALTER TABLE casos ADD COLUMN carpeta_drive VARCHAR(300) NULL;
