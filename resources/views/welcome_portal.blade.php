<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>CreaMed — Portal Institucional de Prescripciones y Farmacia</title>
    <style>
        :root {
            --primary: #0f172a;
            --accent: #0284c7;
            --emerald: #059669;
            --surface: #ffffff;
            --bg: #f1f5f9;
            --border: #cbd5e1;
            --muted: #475569;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
            background: var(--bg);
            color: var(--primary);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .container {
            width: 100%;
            max-width: 860px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 36px;
            box-shadow: 0 10px 30px rgba(15, 23, 42, 0.06);
        }
        .badge {
            display: inline-block;
            background: #e0f2fe;
            color: #0369a1;
            font-size: 12px;
            font-weight: 700;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            padding: 6px 12px;
            border-radius: 999px;
            margin-bottom: 14px;
        }
        h1 { font-size: 28px; margin-bottom: 8px; }
        .subtitle { color: var(--muted); font-size: 15px; margin-bottom: 28px; line-height: 1.5; }
        .lookup-box {
            background: #f8fafc;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 20px;
            margin-bottom: 28px;
        }
        .lookup-box label {
            display: block;
            font-weight: 600;
            font-size: 14px;
            margin-bottom: 10px;
        }
        .lookup-row { display: flex; gap: 10px; flex-wrap: wrap; }
        .lookup-row input {
            flex: 1;
            min-width: 220px;
            padding: 12px 14px;
            border: 1px solid var(--border);
            border-radius: 10px;
            font-size: 14px;
            font-family: ui-monospace, monospace;
        }
        .lookup-row button {
            background: var(--accent);
            color: #fff;
            border: none;
            border-radius: 10px;
            padding: 12px 20px;
            font-weight: 600;
            cursor: pointer;
            font-size: 14px;
        }
        .lookup-row button:hover { background: #0369a1; }
        .grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(260px, 1fr)); gap: 16px; }
        .card {
            display: block;
            text-decoration: none;
            color: inherit;
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 20px;
            transition: border-color 0.2s, transform 0.2s;
        }
        .card:hover { border-color: var(--accent); transform: translateY(-2px); }
        .card-pharmacy:hover { border-color: var(--emerald); }
        .card h2 { font-size: 18px; margin-bottom: 6px; }
        .card p { font-size: 13.5px; color: var(--muted); line-height: 1.45; margin-bottom: 12px; }
        .card .link { font-size: 13px; font-weight: 700; color: var(--accent); }
        .card-pharmacy .link { color: var(--emerald); }
        .error { color: #dc2626; font-size: 13px; margin-top: 8px; display: none; }
    </style>
</head>
<body>
    <main class="container">
        <span class="badge">Plataforma Clínica CreaMed</span>
        <h1>Verificación Institucional de Récipes</h1>
        <p class="subtitle">
            Consulte la autenticidad criptográfica (SHA-256 / PKI X.509) de un récipe electrónico mediante su código QR o hash, o acceda al portal operativo correspondiente.
        </p>

        <section class="lookup-box">
            <label for="hash-input">Consultar récipe por Hash o enlace QR</label>
            <form id="lookup-form" class="lookup-row">
                <input
                    id="hash-input"
                    type="text"
                    placeholder="Pegue el hash de 64 caracteres o la URL de verificación..."
                    autocomplete="off"
                >
                <button type="submit">Verificar Récipe</button>
            </form>
            <p id="lookup-error" class="error">Ingrese un hash SHA-256 válido o un enlace de verificación de CreaMed.</p>
        </section>

        <section class="grid">
            <a class="card card-pharmacy" href="/farmacia">
                <h2>Portal de Farmacia</h2>
                <p>Despacho autenticado de recetas médicas, validación de saldo por renglón y trazabilidad de entregas parciales o totales.</p>
                <span class="link">Ingresar a /farmacia &rarr;</span>
            </a>
            <a class="card" href="/admin">
                <h2>Panel Administrativo</h2>
                <p>Gestión de usuarios, validación sanitaria de médicos, catálogo Vademécum Rangel y bitácora de auditoría legal.</p>
                <span class="link">Ingresar a /admin &rarr;</span>
            </a>
        </section>
    </main>

    <script>
        document.getElementById('lookup-form').addEventListener('submit', function (event) {
            event.preventDefault();
            var raw = (document.getElementById('hash-input').value || '').trim();
            var errorEl = document.getElementById('lookup-error');
            errorEl.style.display = 'none';

            var match = raw.match(/([a-fA-F0-9]{64})/);
            if (!match) {
                errorEl.style.display = 'block';
                return;
            }

            window.location.href = '/public/prescriptions/' + match[1].toLowerCase();
        });
    </script>
</body>
</html>
