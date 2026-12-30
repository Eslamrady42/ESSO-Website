# ESSO Website

ESSO — Engineering Smart Solutions Office.

This repository contains the ESSO website and Smart Home AI Configurator source.

## Stack
- HTML / CSS / Vanilla JavaScript
- PHP 8.2+
- OpenAI Responses API (ChatGPT vision and structured JSON output)
- File-based project/runtime storage

## Smart Home flow
Requirements → floor-plan upload → OpenAI visual analysis → room/floor identification → ESSO rules engine → preliminary BOQ and room-by-room device distribution → final design request.

The customer-facing result is a readable quantity report. It does not include a 2D floor-plan viewer or a 3D digital twin.

## OpenAI configuration
Set these values on the PHP server in `.env` or the hosting provider's environment/secrets panel:

```ini
OPENAI_API_KEY=your_server_side_api_key
OPENAI_MODEL=gpt-6.2-sol
OPENAI_REASONING_EFFORT=high
OPENAI_MAX_OUTPUT_TOKENS=32768
OPENAI_TIMEOUT=240
```

The API key must remain on the PHP server. Never put it in browser JavaScript, Vite variables, source control, or a public configuration file. The Responses API receives images as high-detail image inputs and PDFs as uploaded `user_data` files. The model returns strict JSON matching the existing ESSO schema; the server then validates it and calculates recommendations/BOQ.

Check `/api/health.php` to confirm that the PHP backend sees the OpenAI configuration. A true `openai_configured` value only confirms that a key is present; make a real analysis request to verify the key, billing and API access.

## Local use
Run through Apache/PHP (for example XAMPP), not by opening HTML with `file://`.

Example: `http://localhost/ESSO-Website/`

## GitHub Pages
GitHub Pages cannot execute PHP. The AI/upload/project API requires a PHP-capable server.
