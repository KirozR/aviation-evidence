<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body { font-family: sans-serif; font-size: 11pt; color: #333; line-height: 1.5; margin: 40px; }
        .header { border-bottom: 2px solid #2563eb; padding-bottom: 10px; margin-bottom: 20px; }
        .header h1 { color: #2563eb; margin: 0; font-size: 24pt; }
        .header p { margin: 5px 0 0 0; color: #666; }
        .section { margin-bottom: 30px; }
        .section-title { font-size: 14pt; font-weight: bold; color: #1e40af; border-left: 4px solid #1e40af; padding-left: 10px; margin-bottom: 15px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 15px; }
        th, td { border: 1px solid #ddd; padding: 8px; text-align: left; }
        th { background-color: #f8fafc; font-weight: bold; font-size: 10pt; }
    </style>
</head>
<body>
    <div class="header">
        <h1>{{ $title }}</h1>
        <p>Generated on {{ now()->format('Y-m-d H:i:s') }}</p>
    </div>

    <div class="section">
        <h2 class="section-title">Test Scenarios</h2>
        <table>
            <thead>
                <tr>
                    <th>#</th>
                    <th>Scenario Name</th>
                    <th>Description</th>
                </tr>
            </thead>
            <tbody>
                @foreach($scenarios as $index => $scenario)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $scenario['name'] }}</td>
                    <td>{{ $scenario['description'] }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</body>
</html>