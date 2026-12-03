# Bibliothèque de sons + montage web (serveur)

## 1. Clé Jamendo (gratuite) pour la bibliothèque de sons
1. Crée un compte sur https://devportal.jamendo.com et crée une application : tu obtiens un « client_id ».
2. Sur Render (Environment) ajoute :  JAMENDO_CLIENT_ID = <ton client_id>
3. Redéploie. Test dans le navigateur :  https://reem-api-igdv.onrender.com/api/music
   (tu dois voir une liste JSON de sons populaires).

Les sons Jamendo sont sous licence Creative Commons (certains « non commerciaux »).
Pour monétiser REEM un jour, passe par Jamendo Licensing. Les tubes commerciaux (labels) ne peuvent pas
être proposés sans accords de licence.

## 2. ffmpeg (déjà expliqué) — rappel
Dockerfile du backend :  RUN apt-get update && apt-get install -y --no-install-recommends ffmpeg && rm -rf /var/lib/apt/lists/*
php.ini : upload_max_filesize=200M, post_max_size=220M, max_execution_time=300, memory_limit=512M
Nginx : client_max_body_size 220M;

## 3. Si tu utilises « php artisan config:cache »
Les variables .env ne sont lues que si elles sont de vraies variables d'environnement (c'est le cas sur Render).
