#!/usr/bin/env sh
set -eu

cd "$(dirname "$0")"

echo "Building Docker image..."
docker compose build

echo "Installing Node dependencies..."
npm install

echo "Installing Playwright Chromium..."
npx playwright install chromium

echo "Setup complete."
echo "Run the app with: docker compose up"
echo "Run PHP tests with: docker compose run --rm app php tests/test.php"
echo "Run browser tests with: docker compose up -d && npm run test:browser && docker compose down"
