-- Migración 007 (15/12/2026): cada usuario del panel guarda si prefiere el modo claro u oscuro.
ALTER TABLE usuarios_panel ADD COLUMN tema VARCHAR(10) NULL;
