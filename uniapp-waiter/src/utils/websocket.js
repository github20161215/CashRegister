/**
 * WebSocket封装
 * 功能：自动重连、心跳检测、消息分发、离线队列
 */

class WebSocketClient {
  constructor() {
    this.ws = null
    this.url = ''
    this.reconnectAttempts = 0
    this.maxReconnectAttempts = 10
    this.reconnectDelay = 3000
    this.heartbeatInterval = null
    this.heartbeatTime = 30000 // 30秒心跳
    this.isConnected = false
    this.listeners = {} // 事件监听
    this.messageQueue = [] // 离线消息队列
  }

  // 初始化连接
  connect(url) {
    if (this.ws && this.isConnected) {
      console.log('WebSocket已连接')
      return
    }

    this.url = url
    console.log('WebSocket连接中:', url)

    this.ws = uni.connectSocket({
      url,
      complete: () => {}
    })

    this.ws.onOpen(() => {
      console.log('WebSocket连接成功')
      this.isConnected = true
      this.reconnectAttempts = 0
      this.startHeartbeat()
      this.flushQueue() // 发送离线队列
      this.emit('open')
    })

    this.ws.onMessage((res) => {
      this.handleMessage(res.data)
    })

    this.ws.onError((err) => {
      console.error('WebSocket错误:', err)
      this.isConnected = false
      this.stopHeartbeat()
      this.emit('error', err)
    })

    this.ws.onClose(() => {
      console.log('WebSocket连接关闭')
      this.isConnected = false
      this.stopHeartbeat()
      this.emit('close')
      this.tryReconnect()
    })
  }

  // 处理消息
  handleMessage(data) {
    try {
      const msg = JSON.parse(data)
      const type = msg.type || msg.event || 'message'
      this.emit(type, msg.data || msg)
      this.emit('message', msg)
    } catch (e) {
      this.emit('message', data)
    }
  }

  // 发送消息
  send(data) {
    const msg = typeof data === 'string' ? data : JSON.stringify(data)

    if (this.isConnected) {
      this.ws.send({ data: msg })
      return true
    } else {
      // 离线时加入队列
      this.messageQueue.push(msg)
      console.log('WebSocket离线，消息加入队列，当前队列长度:', this.messageQueue.length)
      return false
    }
  }

  // 发送离线队列
  flushQueue() {
    if (this.messageQueue.length === 0) return
    console.log('发送离线队列，数量:', this.messageQueue.length)
    while (this.messageQueue.length > 0) {
      const msg = this.messageQueue.shift()
      this.ws.send({ data: msg })
    }
  }

  // 心跳
  startHeartbeat() {
    this.stopHeartbeat()
    this.heartbeatInterval = setInterval(() => {
      if (this.isConnected) {
        this.send({ type: 'ping', timestamp: Date.now() })
      }
    }, this.heartbeatTime)
  }

  stopHeartbeat() {
    if (this.heartbeatInterval) {
      clearInterval(this.heartbeatInterval)
      this.heartbeatInterval = null
    }
  }

  // 重连
  tryReconnect() {
    if (this.reconnectAttempts >= this.maxReconnectAttempts) {
      console.log('达到最大重连次数，停止重连')
      this.emit('reconnect_failed')
      return
    }

    this.reconnectAttempts++
    const delay = this.reconnectDelay * Math.min(this.reconnectAttempts, 5) // 递增延迟，最大5倍
    console.log(`第${this.reconnectAttempts}次重连，${delay}ms后...`)

    setTimeout(() => {
      this.connect(this.url)
    }, delay)
  }

  // 事件监听
  on(event, callback) {
    if (!this.listeners[event]) {
      this.listeners[event] = []
    }
    this.listeners[event].push(callback)
  }

  off(event, callback) {
    if (!this.listeners[event]) return
    if (callback) {
      this.listeners[event] = this.listeners[event].filter(cb => cb !== callback)
    } else {
      delete this.listeners[event]
    }
  }

  emit(event, data) {
    if (!this.listeners[event]) return
    this.listeners[event].forEach(cb => {
      try {
        cb(data)
      } catch (e) {
        console.error('WebSocket事件处理错误:', e)
      }
    })
  }

  // 关闭连接
  close() {
    this.stopHeartbeat()
    this.reconnectAttempts = this.maxReconnectAttempts // 阻止重连
    if (this.ws) {
      this.ws.close()
      this.ws = null
    }
    this.isConnected = false
  }

  // 手动重连
  reconnect() {
    this.reconnectAttempts = 0
    this.close()
    setTimeout(() => {
      this.connect(this.url)
    }, 500)
  }
}

// 单例
const wsClient = new WebSocketClient()

export default wsClient
export { WebSocketClient }
