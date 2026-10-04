docker run --rm -i `
  --add-host "host.docker.internal:host-gateway" `
  -v "e:/laravel/payments/PaymentExchange/tests/stress:/scripts" `
  grafana/k6:latest run `
  -e BASE_URL=http://host.docker.internal:8000 `
  -e ADMIN_EMAIL=admin@example.com `
  -e ADMIN_PASSWORD=password `
  -e USER_EMAIL=test@example.com `
  -e USER_PASSWORD=password `
  /scripts/scenarios/public.js
