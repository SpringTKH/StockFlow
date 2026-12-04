# StockFlow Frontend

React, TypeScript and Vite foundation for the StockFlow application.

## Development

```bash
npm install
cp .env.example .env
npm run dev
```

Configure `VITE_API_BASE_URL` to the Laravel API base URL. The local default
is `http://localhost:8000/api`, and the backend health endpoint is
`GET /api/health`.

## Checks

```bash
npm run typecheck
npm run lint
npm run build
```
