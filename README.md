# nico-apps

Apps personales en una sola instalación de Laravel: **Viajes y eventos** (gastos compartidos y quién le debe a quién),
**Restaurante** (repartir una cuenta) y **Presupuesto** (presupuesto mensual y gastos reales).

```bash
make up                              # levanta todo en Docker → http://localhost:8090
make artisan c="app:create-admin"    # crea tu usuario
make seed                            # opcional: datos de ejemplo (viaje Paipa 2026, presupuesto inventado)
make test
```

Solo hace falta Docker Desktop. Convenciones y reglas del repo: [CLAUDE.md](CLAUDE.md).
Cómo está hecho: [ARCHITECTURE.md](ARCHITECTURE.md).
