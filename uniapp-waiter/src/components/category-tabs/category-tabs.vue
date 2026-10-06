<template>
  <scroll-view class="category-tabs" scroll-x :scroll-into-view="scrollIntoId" scroll-with-animation>
    <view class="tabs-inner">
      <view
        v-for="(item, index) in list"
        :key="item.id || index"
        :id="'tab-' + (item.id || index)"
        class="tab-item"
        :class="{ active: currentId === (item.id || index) }"
        @click="handleSelect(item, index)"
      >
        <text class="tab-name">{{ item.name }}</text>
        <text class="tab-name-en" v-if="item.name_en && showBilingual">{{ item.name_en }}</text>
        <view class="tab-badge" v-if="item.count && item.count > 0">{{ item.count }}</view>
      </view>
    </view>
  </scroll-view>
</template>

<script>
export default {
  name: 'CategoryTabs',
  props: {
    list: {
      type: Array,
      default: () => []
    },
    value: {
      type: [String, Number],
      default: ''
    },
    showBilingual: {
      type: Boolean,
      default: false
    }
  },
  data() {
    return {
      currentId: '',
      scrollIntoId: ''
    }
  },
  watch: {
    value: {
      immediate: true,
      handler(val) {
        this.currentId = val
      }
    },
    list: {
      immediate: true,
      handler(newList) {
        if (newList.length > 0 && !this.currentId) {
          const first = newList[0]
          this.currentId = first.id || 0
          this.$emit('input', this.currentId)
          this.$emit('select', first, 0)
        }
      }
    }
  },
  methods: {
    handleSelect(item, index) {
      const id = item.id || index
      this.currentId = id
      this.scrollIntoId = 'tab-' + id
      this.$emit('input', id)
      this.$emit('select', item, index)
    }
  }
}
</script>

<style scoped>
.category-tabs {
  width: 100%;
  white-space: nowrap;
  background: #fff;
  border-bottom: 1px solid #EDF1F7;
}

.tabs-inner {
  display: inline-flex;
  padding: 0 8px;
}

.tab-item {
  display: inline-flex;
  flex-direction: column;
  align-items: center;
  padding: 12px 16px;
  position: relative;
  cursor: pointer;
}

.tab-item.active {
  color: #2563EB;
}

.tab-item.active::after {
  content: '';
  position: absolute;
  bottom: 0;
  left: 50%;
  transform: translateX(-50%);
  width: 24px;
  height: 3px;
  background: #2563EB;
  border-radius: 2px;
}

.tab-name {
  font-size: 15px;
  color: #475569;
  font-weight: 500;
}

.tab-item.active .tab-name {
  color: #2563EB;
  font-weight: 600;
}

.tab-name-en {
  font-size: 10px;
  color: #8A94A6;
  margin-top: 2px;
}

.tab-badge {
  position: absolute;
  top: 6px;
  right: 4px;
  min-width: 16px;
  height: 16px;
  background: #EA580C;
  color: #fff;
  font-size: 10px;
  border-radius: 8px;
  display: flex;
  align-items: center;
  justify-content: center;
  padding: 0 4px;
}
</style>
