# nico-apps

Apps personales en una sola instalación de Laravel. La primera: **Viajes** (gastos compartidos y quién le
debe a quién).

```bash
make up                              # levanta todo en Docker → http://localhost:8090
make artisan c="app:create-admin"    # crea tu usuario
make seed                            # opcional: viaje de ejemplo (Paipa 2026)
make test
```

Solo hace falta Docker Desktop. Convenciones y reglas del repo: [CLAUDE.md](CLAUDE.md).
Cómo está hecho: [ARCHITECTURE.md](ARCHITECTURE.md).
