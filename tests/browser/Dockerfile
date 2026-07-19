# Playwright runner for the Roundcube password-form test.
#
# The base image ships the browsers (/ms-playwright) but not the `playwright`
# npm package, so it is installed here. Building this image is the only setup
# step — nothing is installed on the host.
FROM mcr.microsoft.com/playwright:v1.55.0-noble

RUN npm install -g playwright@1.55.0
ENV NODE_PATH=/usr/lib/node_modules

WORKDIR /test
