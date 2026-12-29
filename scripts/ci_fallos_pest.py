#!/usr/bin/env python3
"""QA-1 · Anota en GitHub las pruebas de Pest que fallaron, a partir del informe JUnit."""
import os
import sys
import xml.etree.ElementTree as ET

path = sys.argv[1]
if not os.path.exists(path):
    sys.exit(0)
failed = []
for case in ET.parse(path).iter('testcase'):
    for kind in ('failure', 'error'):
        node = case.find(kind)
        if node is not None:
            failed.append((case.get('name', ''), (node.text or '').strip()))
escape = lambda s: s.replace('%', '%25').replace('\r', '').replace('\n', '%0A')
# GitHub muestra hasta 10 avisos por paso: van agrupados.
size = max(1, -(-len(failed) // 9))
for i in range(0, len(failed), size):
    body = '\n\n'.join(f'{name}\n{text[:700]}' for name, text in failed[i:i + size])
    print(f'::error title=Pruebas de la API ({len(failed)} fallidas)::{escape(body)[:3800]}')
