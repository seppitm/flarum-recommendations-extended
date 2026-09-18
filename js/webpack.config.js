const config = require('flarum-webpack-config');

// 关闭 source map，避免构建产物泄露源码并减小体积
module.exports = { ...config(), devtool: false };
