FROM php:8.3-cli
RUN apt-get update && apt-get install -y curl git unzip python3 python3-pip ffmpeg \
 && pip3 install --break-system-packages yt-dlp bgutil-ytdlp-pot-provider \
 && curl -fsSL https://deno.land/install.sh | sh \
 && git clone --depth 1 https://github.com/Brainicism/bgutil-ytdlp-pot-provider /bgutil
ENV PATH="/root/.deno/bin:$PATH"
WORKDIR /app
COPY . /app
RUN chmod +x start.sh
CMD ["./start.sh"]
