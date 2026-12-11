#!/usr/bin/env python3
"""Verificador independiente del manifiesto de evidencia de GestiaHR (CUM-8, RN-CUM-14).

Uso:  python3 verificar.py manifiesto.json

Recalcula, sin acceso al sistema, la huella de cada asiento del libro de cumplimiento y su encadenamiento:
  payload_hash = SHA-256(contenido canónico)            (solo si el manifiesto trae el contenido)
  entry_hash   = SHA-256(prev_hash|tenant_id|chain_key|seq|entry_type|subject_type|subject_id|actor_kind|actor_user_id|occurred_at|payload_hash)
El primer asiento de la cadena enlaza con la huella génesis (64 ceros). Sale con código 0 si todo cuadra.
"""
import hashlib
import json
import sys


def sha(text):
    return hashlib.sha256(text.encode("utf-8")).hexdigest()


def main(path):
    raw = open(path, encoding="utf-8").read()
    m = json.loads(raw)
    print("huella del manifiesto:", sha(raw))
    prev = m["genesis_hash"]
    errors = 0
    for e in m["entries"]:
        if e["prev_hash"] != prev:
            print("asiento", e["seq"], "no enlaza con el anterior")
            errors += 1
        if e.get("payload_canonical") is not None and sha(e["payload_canonical"]) != e["payload_hash"]:
            print("asiento", e["seq"], "contenido alterado")
            errors += 1
        parts = [e["prev_hash"], m["tenant_id"], m["chain_key"], str(e["seq"]), e["entry_type"], e["subject_type"], e["subject_id"],
                 e["actor_kind"], e["actor_user_id"] or "", e["occurred_at"], e["payload_hash"]]
        if sha("|".join(parts)) != e["entry_hash"]:
            print("asiento", e["seq"], "huella del asiento no cuadra")
            errors += 1
        prev = e["entry_hash"]
    head = m["chain_heads"].get(m["chain_key"])
    if m["entries"] and head and head["entry_hash"] != prev:
        print("la cabeza de cadena no coincide con el último asiento")
        errors += 1
    print("asientos:", len(m["entries"]), "· errores:", errors)
    return 0 if errors == 0 else 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1] if len(sys.argv) > 1 else "manifiesto.json"))
