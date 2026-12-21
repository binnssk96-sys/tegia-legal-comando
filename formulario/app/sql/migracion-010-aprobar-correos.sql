-- 21/12/2026: CRM 2.0. Cada correo del flujo (#1, #2…) se aprueba por separado.
-- Editar un correo solo reinicia la aprobación de ese correo (antes dejaba todo el flujo en borrador).
-- Un correo sin aprobar no se programa ni sale; aprobar el #1 aprueba también los grupos de empresas que esperan.
ALTER TABLE flujo_pasos ADD COLUMN aprobado_en DATETIME NULL;
ALTER TABLE flujo_pasos ADD COLUMN aprobado_por INT NULL;
