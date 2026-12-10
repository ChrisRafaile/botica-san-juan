"""Subida a Cloudflare R2 (API compatible con S3) con las variables R2_* de Laravel.

Nunca sobrescribe: si la clave ya existe en el bucket, la subida se rechaza.
"""
from __future__ import annotations

import os


class R2:
    def __init__(self) -> None:
        import boto3
        from botocore.config import Config

        faltan = [v for v in ("R2_BUCKET", "R2_PUBLIC_URL", "R2_ACCESS_KEY_ID", "R2_SECRET_ACCESS_KEY") if not os.environ.get(v)]
        endpoint = os.environ.get("R2_ENDPOINT") or (
            f"https://{os.environ['R2_ACCOUNT_ID']}.r2.cloudflarestorage.com" if os.environ.get("R2_ACCOUNT_ID") else ""
        )
        if not endpoint:
            faltan.append("R2_ENDPOINT o R2_ACCOUNT_ID")
        if faltan:
            raise SystemExit("Faltan variables de entorno: " + ", ".join(faltan))

        self.bucket = os.environ["R2_BUCKET"]
        self.url_publica = os.environ["R2_PUBLIC_URL"].rstrip("/")
        self.cliente = boto3.client(
            "s3",
            endpoint_url=endpoint,
            aws_access_key_id=os.environ["R2_ACCESS_KEY_ID"],
            aws_secret_access_key=os.environ["R2_SECRET_ACCESS_KEY"],
            region_name=os.environ.get("R2_REGION", "auto"),
            config=Config(retries={"max_attempts": 3, "mode": "standard"}),
        )

    def existe(self, clave: str) -> bool:
        from botocore.exceptions import ClientError

        try:
            self.cliente.head_object(Bucket=self.bucket, Key=clave)
            return True
        except ClientError as e:
            if e.response.get("Error", {}).get("Code") in ("404", "NoSuchKey", "NotFound"):
                return False
            raise

    def subir_sin_sobrescribir(self, clave: str, webp: bytes) -> str:
        if self.existe(clave):
            raise FileExistsError(f"ya existe en R2: {clave}")
        self.cliente.put_object(
            Bucket=self.bucket,
            Key=clave,
            Body=webp,
            ContentType="image/webp",
            CacheControl="public, max-age=31536000, immutable",
        )
        return self.url(clave)

    def url(self, clave: str) -> str:
        return f"{self.url_publica}/{clave}"
