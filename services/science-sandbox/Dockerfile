FROM python:3.12-slim

ENV PYTHONDONTWRITEBYTECODE=1 \
    PYTHONUNBUFFERED=1 \
    MPLBACKEND=Agg \
    MPLCONFIGDIR=/tmp/matplotlib \
    PIP_NO_CACHE_DIR=1

WORKDIR /app

COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt \
    && useradd --create-home --shell /usr/sbin/nologin sandbox

COPY sandbox_app.py .

RUN mkdir -p /tmp/matplotlib && chown -R sandbox:sandbox /app /tmp/matplotlib

USER sandbox

EXPOSE 8090

CMD ["uvicorn", "sandbox_app:app", "--host", "0.0.0.0", "--port", "8090", "--workers", "1"]
