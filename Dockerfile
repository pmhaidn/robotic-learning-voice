FROM node:22-alpine

RUN apk add --no-cache python3 py3-pip \
  && pip3 install --no-cache-dir --break-system-packages edge-tts

WORKDIR /app

COPY package*.json ./
RUN npm ci

COPY . .
RUN npm run build

EXPOSE 4173

CMD ["npm", "run", "preview", "--", "--host", "0.0.0.0", "--port", "4173"]
