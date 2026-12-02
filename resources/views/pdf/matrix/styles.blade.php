@page { margin: 18px; }
body { font-family: dejavusans, sans-serif; font-size: 8px; color: #262626; direction: {{ $direction }}; text-align: {{ $direction === 'rtl' ? 'right' : 'left' }}; }
table { width: 100%; border-collapse: collapse; }
th { background: #be1f24; color: #ffffff; font-weight: bold; padding: 3px 4px; border: 1px solid #a3a3a3; }
td { padding: 3px 4px; border: 1px solid #d4d4d4; vertical-align: top; }
.filters td { border: 0; background: none; padding: 1px 4px; font-size: 9px; }
.filters td:first-child { font-weight: bold; width: 90px; }
