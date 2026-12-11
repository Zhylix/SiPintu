module.exports = {
  apps: [
    {
      name: 'sipintu-queue',
      script: 'php',
      args: 'artisan queue:work --sleep=3 --tries=3 --max-time=3600',
      cwd: __dirname,
      interpreter: 'none',
      instances: 1,
      exec_mode: 'fork',
      autorestart: true,
      watch: false,
      max_memory_restart: '256M',
    },
    {
      name: 'sipintu-scheduler',
      script: 'php',
      args: 'artisan schedule:work',
      cwd: __dirname,
      interpreter: 'none',
      instances: 1,
      exec_mode: 'fork',
      autorestart: true,
      watch: false,
      max_memory_restart: '256M',
    },
  ],
};
