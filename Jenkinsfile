// ecomshop2: deploy a branch to the home-lab staging servers (app1, app2).
//
// Runs only when you click "Build with Parameters" in Jenkins. Clicking is the approval.
// The job itself is defined in home-lab (Job DSL in JCasC); this file lives in the app repo,
// and Jenkins reads it from the branch you deploy, so each branch carries its own pipeline.
//
// Stages:
//   0. Servers up:   app1 and app2 must answer, so a stopped server fails in seconds, not after the tests
//   1. Test & Build: frontend lint/typecheck/Vitest, backend Pest against a throwaway MariaDB 11.8,
//                    PHPStan (warning only), then the release is built once
//   2. Deploy:       app1, then app2, with a health check after each
//
// Server layout on app1/app2:
//   /var/www/ecomshop/releases/<release>/   one folder per deploy
//   /var/www/ecomshop/current -> releases/<release>
//   /var/www/ecomshop/shared/.env           Laravel settings (same APP_KEY on both)
//   /var/www/ecomshop/shared/storage/       logs, caches, sessions, uploads

pipeline {
    agent none

    // Keep these identical to the job definition in home-lab (jcasc jobs), which needs them
    // before this file is even read: BRANCH decides which branch's Jenkinsfile is loaded.
    parameters {
        string(name: 'BRANCH', defaultValue: 'main', description: 'Branch to test and deploy to staging')
        booleanParam(name: 'RUN_MIGRATIONS', defaultValue: true, description: 'Run "php artisan migrate --force" during the deploy (first server only)')
    }

    options {
        timestamps()
        buildDiscarder(logRotator(numToKeepStr: '30'))
        disableConcurrentBuilds()   // two deploys at once would fight over "current"
        skipDefaultCheckout()       // checkout happens once, in Checkout; Deploy works from the stash
    }

    environment {
        SERVERS       = 'app1.home.arpa app2.home.arpa'   // deployed in this order, one at a time
        DEPLOY_USER   = 'deploy'
        APP_ROOT      = '/var/www/ecomshop'
        KEEP_RELEASES = '5'
    }

    stages {

        // ------------------------------------------------------------------
        // 0. Servers up: fail fast when app1/app2 are stopped
        // ------------------------------------------------------------------
        stage('Servers up') {
            agent { label 'docker' }
            steps {
                sh '''
                    set -eu
                    down=""
                    for server in $SERVERS; do
                      if curl -fsS -o /dev/null --max-time 5 -H 'Host: api.ecomshop.home.arpa' "http://$server/up"; then
                        echo "$server is up."
                      else
                        down="$down $server"
                      fi
                    done
                    if [ -n "$down" ]; then
                      echo "Not reachable:$down. Start them in Proxmox, then build again."
                      exit 1
                    fi
                '''
            }
        }

        // ------------------------------------------------------------------
        // 1. Test & Build: everything on docker-agent, in one workspace
        // ------------------------------------------------------------------
        stage('Test & Build') {
            agent { label 'docker' }

            environment {
                // Throwaway test database, like "services: mariadb" in GitHub Actions.
                DB_CONTAINER  = "mariadb-${env.BUILD_TAG}"
                DB_CONNECTION = 'mariadb'
                DB_HOST       = '127.0.0.1'
                DB_DATABASE   = 'ecomshop_test'
                DB_USERNAME   = 'ecomshop'
                DB_PASSWORD   = 'secret'
            }

            stages {
                stage('Checkout') {
                    steps {
                        checkout scm   // the branch named in BRANCH, as set in the job definition
                        script {
                            // Release name, e.g. 20261231-1130-12-a1b2c3d (date, build number, commit)
                            def commit = sh(script: 'git rev-parse --short HEAD', returnStdout: true).trim()
                            def stamp  = sh(script: 'date +%Y%m%d-%H%M', returnStdout: true).trim()
                            env.RELEASE = "${stamp}-${env.BUILD_NUMBER}-${commit}"
                            currentBuild.displayName = "#${env.BUILD_NUMBER} ${params.BRANCH} ${commit}"
                        }
                        sh 'mkdir -p reports'
                    }
                }

                stage('Tests') {
                    parallel {
                        stage('Frontend') {
                            steps {
                                dir('frontend') {
                                    sh 'npm ci'
                                    sh 'npm run lint'
                                    sh 'npm run typecheck'
                                    sh 'npm run test -- --reporter=default --reporter=junit --outputFile=../reports/frontend-junit.xml'
                                }
                            }
                        }

                        stage('Backend') {
                            stages {
                                stage('Start MariaDB') {
                                    steps {
                                        // -p 127.0.0.1::3306 picks a free port, so builds never collide.
                                        sh '''
                                            docker rm -f "$DB_CONTAINER" >/dev/null 2>&1 || true
                                            docker run -d --name "$DB_CONTAINER" \
                                              -e MARIADB_DATABASE="$DB_DATABASE" \
                                              -e MARIADB_USER="$DB_USERNAME" \
                                              -e MARIADB_PASSWORD="$DB_PASSWORD" \
                                              -e MARIADB_ROOT_PASSWORD="$DB_PASSWORD" \
                                              -p 127.0.0.1::3306 \
                                              mariadb:11.8
                                        '''
                                    }
                                }
                                stage('Install') {
                                    steps {
                                        dir('backend') {
                                            sh 'composer install --no-interaction --prefer-dist --no-progress'
                                            sh 'cp .env.example .env.testing'
                                            sh 'php artisan key:generate --env=testing'
                                        }
                                    }
                                }
                                stage('Wait for MariaDB') {
                                    steps {
                                        sh '''
                                            for i in $(seq 1 60); do
                                              if docker exec "$DB_CONTAINER" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
                                                echo "MariaDB is ready."; exit 0
                                              fi
                                              sleep 2
                                            done
                                            echo "MariaDB did not become ready in time."
                                            docker logs "$DB_CONTAINER" | tail -n 50
                                            exit 1
                                        '''
                                    }
                                }
                                stage('Pest') {
                                    steps {
                                        dir('backend') {
                                            sh '''
                                                export DB_PORT=$(docker port "$DB_CONTAINER" 3306/tcp | head -n 1 | awk -F: '{print $NF}')
                                                echo "Testing against MariaDB on 127.0.0.1:$DB_PORT"
                                                vendor/bin/pest --log-junit ../reports/backend-junit.xml
                                            '''
                                        }
                                    }
                                }
                                stage('PHPStan') {
                                    steps {
                                        dir('backend') {
                                            // Problems mark the build UNSTABLE (yellow) instead of failing it.
                                            catchError(buildResult: 'UNSTABLE', stageResult: 'UNSTABLE') {
                                                sh 'composer stan'
                                            }
                                        }
                                    }
                                }
                            }
                            post {
                                always {
                                    sh 'docker rm -f "$DB_CONTAINER" >/dev/null 2>&1 || true'
                                }
                            }
                        }
                    }
                }

                stage('Build release') {
                    steps {
                        dir('backend') {
                            // Production dependencies only (removes the test tools installed above).
                            // Also publishes Filament's assets into public/.
                            sh 'composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist --no-progress'
                        }
                        dir('frontend') {
                            // .output/ is a self-contained Node server. Settings come at runtime
                            // from shared/frontend.env on the servers.
                            sh 'npm run build'
                        }
                        sh '''
                            rm -rf build
                            mkdir -p "build/$RELEASE/backend" "build/$RELEASE/frontend"
                            rsync -a \
                              --exclude '.git' --exclude 'node_modules' --exclude 'tests' \
                              --exclude '.env' --exclude '.env.*' --exclude 'storage' \
                              backend/ "build/$RELEASE/backend/"
                            cp -a frontend/.output "build/$RELEASE/frontend/.output"
                            du -sh "build/$RELEASE"
                        '''
                        // Keep the release for the Deploy stage, which may run in another workspace.
                        stash name: 'release', includes: 'build/**'
                    }
                }
            }

            post {
                always {
                    junit allowEmptyResults: true, testResults: 'reports/*.xml'
                }
            }
        }

        // ------------------------------------------------------------------
        // 2. Deploy: app1, then app2
        // ------------------------------------------------------------------
        stage('Deploy') {
            agent { label 'docker' }
            steps {
                unstash 'release'
                sshagent(credentials: ['ecomshop-deploy']) {
                    sh '''
                        set -eu
                        SSH="ssh -o BatchMode=yes -o StrictHostKeyChecking=accept-new"
                        first=yes

                        for server in $SERVERS; do
                          echo "=============== $server ==============="
                          target="$DEPLOY_USER@$server"
                          rel="$APP_ROOT/releases/$RELEASE"

                          # 1. Copy the release.
                          rsync -az --delete -e "$SSH" "build/$RELEASE/" "$target:$rel/"

                          # 2. Link shared files, migrate (first server only), cache,
                          #    switch "current", reload services, remove old releases.
                          $SSH "$target" RELEASE="$RELEASE" APP_ROOT="$APP_ROOT" KEEP="$KEEP_RELEASES" \
                            MIGRATE="$([ "$first" = yes ] && [ "${RUN_MIGRATIONS:-true}" = true ] && echo yes || echo no)" \
                            'bash -s' <<'REMOTE'
set -eu
umask 002
rel="$APP_ROOT/releases/$RELEASE"
cd "$rel/backend"

ln -sfn "$APP_ROOT/shared/.env" .env
ln -sfn "$APP_ROOT/shared/storage" storage
php artisan storage:link --force

if [ "$MIGRATE" = yes ]; then
  php artisan migrate --force
fi

php artisan optimize

ln -sfn "$rel" "$APP_ROOT/current.new"
mv -T "$APP_ROOT/current.new" "$APP_ROOT/current"

sudo systemctl reload php8.5-fpm
sudo systemctl restart ecomshop-nuxt

cd "$APP_ROOT/releases"
ls -1t | tail -n +$((KEEP + 1)) | xargs -r rm -rf
REMOTE

                          # 3. Health check this server before moving on.
                          for i in $(seq 1 30); do
                            if curl -fsS -o /dev/null -H 'Host: api.ecomshop.home.arpa' "http://$server/up" \
                               && curl -fsS -o /dev/null -H 'Host: ecomshop.home.arpa' "http://$server/"; then
                              echo "$server is healthy."
                              break
                            fi
                            if [ "$i" = 30 ]; then
                              echo "$server did not become healthy, stopping the deploy."
                              exit 1
                            fi
                            sleep 2
                          done

                          first=no
                        done
                    '''
                }
            }
            post {
                success {
                    echo "Deployed ${env.RELEASE} (branch ${params.BRANCH}): http://ecomshop.home.arpa"
                }
                failure {
                    echo 'Deploy failed. Servers not yet reached keep running the previous release.'
                }
            }
        }
    }
}
