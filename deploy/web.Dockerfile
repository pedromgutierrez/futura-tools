# Front (Vue) compilado + Caddy: HTTPS automático (Let's Encrypt) e proxy de /api para a API.
# Contexto do build: raiz do repositório.
FROM node:22-alpine AS build
WORKDIR /app
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
# API no mesmo domínio: URLs relativas (/api/...).
ENV VITE_API_BASE=""
RUN npm run build

FROM caddy:2-alpine
COPY --from=build /app/dist /srv
COPY deploy/Caddyfile /etc/caddy/Caddyfile
