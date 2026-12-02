# Montage web : installer ffmpeg sur le backend (Render / Docker)

1. Dans le Dockerfile du backend Laravel, ajoute (après la ligne FROM / avant l'installation de composer) :

    RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg \
        && rm -rf /var/lib/apt/lists/*

   (Image basée sur Alpine : `RUN apk add --no-cache ffmpeg`)

2. Limites d'envoi (fichiers vidéo) :
   - php.ini : upload_max_filesize=200M, post_max_size=220M, max_execution_time=300, memory_limit=512M
   - Nginx   : client_max_body_size 220M;

3. (Option) .env : FFMPEG_PATH=/usr/bin/ffmpeg  FFPROBE_PATH=/usr/bin/ffprobe

4. Redéploie, puis vérifie :  ffmpeg -version  (shell Render ou docker exec)
